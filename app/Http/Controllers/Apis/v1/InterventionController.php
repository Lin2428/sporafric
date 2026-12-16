<?php

namespace App\Http\Controllers\Apis\v1;

use App\Enum\InterventionStatus;
use App\Enum\InterventionType;
use App\Enum\InterventionTypeService;
use App\Http\Controllers\Controller;
use App\Models\Generator;
use App\Models\Intervention;
use App\Models\InterventionFiche;
use App\Services\ClientReportService;
use App\Utils\NumberUtils;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;


class InterventionController extends Controller
{
    public function index()
    {
        $user = auth()->user();

        $interventionsQuery = Intervention::query()
            ->whereHas("interventionTechniciens", function ($query) use ($user) {
                return $query->where("technicien_id", $user->technicien_id);
            })->whereDate("date_planifiee", "=", now());

        $data = (clone $interventionsQuery)
            ->without(['interventionTechniciens', 'pieces', 'newGenerator', 'fiches'])
            ->with(['customer:id,name', 'generator:id,name,reference,next_vidange'])
            ->whereNotNull('date_planifiee')
            ->whereDate('date_planifiee', now())
            ->where('cancelled', false)
            ->orderBy('date_planifiee')
            ->get()
            ->map(fn(Intervention $intervention) => [
                'id' => $intervention->id,
                'numero' => $intervention->numero,
                'date_planifiee' => $intervention->date_planifiee,
                'start_date' => $intervention->start_date,
                'end_date' => $intervention->end_date,
                'type' => $intervention->type,
                'type_label' => InterventionType::tryFrom((string)$intervention->type)?->label(),
                'status' => $intervention->status,
                'status_label' => InterventionStatus::tryFrom((string)$intervention->status)?->label(),
                'customer' => $intervention->devis?->customer?->name ?? $intervention->contract?->customer?->name ?? $intervention->customer?->name,
                'generator' => $intervention->generator?->name,
                'generator_houres' => $intervention->houres,
                'consta' => $intervention->description_panne,
                'travaux' => $intervention->travaux,
                'nex_vidange' => $intervention->generator?->next_vidange,
                'site' => $intervention->site ?? $intervention->contract?->generators?->first()?->pivot?->site ?? $intervention->devis?->generators?->first()?->pivot?->site,
                'phone' => $intervention->contract?->generators?->first()?->pivot?->contact_phone ?? $intervention->devis?->generators?->first()?->pivot?->contact_phone ?? $intervention->customer?->contact_c_phone,
                // Destinataire pré-rempli du compte rendu (modifiable au moment de la signature)
                'email' => ClientReportService::recipient($intervention),
                'signed' => (bool) ($intervention->signature_path || $intervention->signature_refusal),
                'images' => $intervention->fiches->map(function (InterventionFiche $fiche) {
                    $data = [];
                    if ($fiche->fiche != null && !str_contains($fiche->fiche, ".pdf")) {
                        $data = [
                            'id' => $fiche->id,
                            'intervention_id' => $fiche->intervention_id,
                            'url' => rtrim(config('app.url'), '/')."/storage/devis/".$fiche->fiche,
                        ];
                    }
                    return $data;
                }),
                'created_at' => $intervention->created_at,
                'updated_at' => $intervention->updated_at,
                'is_synced' => $intervention->is_synced,
            ]);

        return response()->json([
            "success" => true,
            "message" => "Interventions chargée avec succès",
            "data" => $data,
            ]);

    }

    public function complete(Request $request, int $id): JsonResponse
    {
        $user = auth()->user();

        $validated = $request->validate(self::fieldWorkRules());

        $intervention = Intervention::query()
            ->whereKey($id)
            ->whereHas('interventionTechniciens', fn ($q) => $q->where('technicien_id', $user->technicien_id))
            ->first();

        if (!$intervention) {
            return response()->json([
                'success' => false,
                'message' => "Cette intervention ne vous est pas assignée.",
            ], 403);
        }

        $this->applyFieldWork($intervention, $validated);

        return $this->fieldWorkResponse($intervention, 'Intervention mise à jour avec succès');
    }

    /**
     * Astreinte créée par le technicien depuis la tablette (appel hors planning) : le contrat /
     * devis / client est déduit du groupe, la date planifiée = début de l'intervention.
     */
    public function store(Request $request): JsonResponse
    {
        $user = auth()->user();

        $validated = $request->validate([
            'generator_id' => ['required', 'integer', 'exists:generators,id'],
            ...self::fieldWorkRules(),
            'start_date'   => ['required', 'date_format:Y-m-d H:i'],
        ]);

        if (!$user->technicien_id) {
            return response()->json([
                'success' => false,
                'message' => "Votre compte n'est pas rattaché à un technicien.",
            ], 403);
        }

        $generator         = Generator::query()->find($validated['generator_id']);
        $contractGenerator = $generator->contractGenerator;
        $devisGenerator    = $contractGenerator ? null : $generator->devisGenerator;
        $typeService       = $devisGenerator ? InterventionTypeService::LOCATION : InterventionTypeService::MAINTENANCE;

        $intervention = DB::transaction(function () use ($validated, $user, $generator, $contractGenerator, $devisGenerator, $typeService) {
            $intervention = new Intervention([
                'numero'           => NumberUtils::intevention_numero($typeService === InterventionTypeService::LOCATION ? 'INT-LOC' : 'INT-MAINT'),
                'type'             => InterventionType::ASTREINTE->value,
                'type_service'     => $typeService->value,
                'type_activite'    => $contractGenerator ? '1' : '0',
                'contract_id'      => $contractGenerator?->contract_id,
                'devis_id'         => $devisGenerator?->devis_id,
                'customer_id'      => $contractGenerator ? null : $devisGenerator?->devis?->customer_id,
                'generator_id'     => $generator->id,
                'site'             => $contractGenerator?->site ?: $devisGenerator?->site,
                'date_prise_appel' => Carbon::parse($validated['start_date']),
                'date_planifiee'   => Carbon::parse($validated['start_date']),
                'astrinte'         => true,
                'user_id'          => $user->id,
            ]);
            $this->applyFieldWork($intervention, $validated);
            $intervention->interventionTechniciens()->attach($user->technicien_id);

            return $intervention;
        });

        return $this->fieldWorkResponse($intervention, 'Astreinte enregistrée avec succès', ['numero' => $intervention->numero]);
    }

    /** Champs saisis sur le terrain (fin d'intervention ou astreinte). */
    private static function fieldWorkRules(): array
    {
        return [
            'rapport' => ['nullable', 'string'],
            'constat' => ['nullable', 'string'],
            'houres' => ['nullable', 'numeric', 'min:0'],
            'statut' => ['required', 'in:en_attente,en_cours,termine,annule'],
            // Début / fin réels saisis par le technicien (heure de Brazzaville) ; la date planifiée n'est jamais modifiée
            'start_date' => ['nullable', 'date_format:Y-m-d H:i'],
            'end_date' => ['nullable', 'date_format:Y-m-d H:i'],
            // Anciennes versions de l'app : heures seules, sur le jour planifié
            'heure_debut' => ['nullable', 'date_format:H:i'],
            'heure_fin' => ['nullable', 'date_format:H:i'],
            ...ClientReportService::rules(),
        ];
    }

    private function applyFieldWork(Intervention $intervention, array $validated): void
    {
        $day = $intervention->date_planifiee ? Carbon::parse($intervention->date_planifiee)->format('Y-m-d') : now()->format('Y-m-d');

        $update = [
            'travaux' => isset($validated['rapport']) ? $this->richText($validated['rapport']) : $intervention->travaux,
            'cancelled' => $validated['statut'] === 'annule',
        ];

        // Constat et compteur saisis sur le terrain (repris dans le compte rendu client)
        if (array_key_exists('constat', $validated) && $validated['constat'] !== null) {
            $update['description_panne'] = $validated['constat'];
        }
        if (isset($validated['houres'])) {
            $update['houres'] = (string) (int) $validated['houres'];
        }

        $update['status'] = match ($validated['statut']) {
            'en_attente' => InterventionStatus::PLANIFIEE->value,
            'en_cours' => InterventionStatus::EN_COURS->value,
            'termine', 'annule' => InterventionStatus::TERMINEE->value,
        };

        if (!empty($validated['start_date'])) {
            $update['start_date'] = Carbon::parse($validated['start_date']);
        } elseif (!empty($validated['heure_debut'])) {
            $update['start_date'] = Carbon::parse("{$day} {$validated['heure_debut']}");
        }

        if (!empty($validated['end_date'])) {
            $update['end_date'] = Carbon::parse($validated['end_date']);
        } elseif (!empty($validated['heure_fin'])) {
            $update['end_date'] = Carbon::parse("{$day} {$validated['heure_fin']}");
        }

        $intervention->fill($update);
        ClientReportService::fill($intervention, $validated);
        $intervention->save();

        // Intervention terminée et signée (ou client absent) → compte rendu au client, une seule fois
        if ($validated['statut'] === 'termine') {
            ClientReportService::rememberSiteEmail($intervention);
            ClientReportService::sendAfterResponse($intervention);
        }
    }

    private function fieldWorkResponse(Intervention $intervention, string $message, array $extra = []): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => [
                'id' => $intervention->id,
                ...$extra,
                'status' => $intervention->status,
                'is_synced' => $intervention->is_synced,
                'signed' => (bool) ($intervention->signature_path || $intervention->signature_refusal),
            ],
        ]);
    }

    /**
     * « Travaux effectués » saisis en texte riche sur la PWA (affiché tel quel dans le panel) :
     * balises de mise en forme du RichEditor uniquement, sans attribut. Texte brut (ancienne
     * version de l'app) → paragraphes.
     */
    private function richText(string $html): ?string
    {
        if (! preg_match('/<[a-z][\s\S]*>/i', $html)) {
            $html = collect(preg_split('/\R{2,}/', trim($html)))
                ->map(fn ($block) => '<p>' . nl2br(e($block), false) . '</p>')
                ->implode('');
        }

        $html = preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', '', $html);
        $html = strip_tags($html, '<p><div><br><strong><b><em><i><u><s><del><ul><ol><li><h1><h2><h3><blockquote>');
        $html = preg_replace('/<(\/?)([a-z0-9]+)\b[^>]*>/i', '<$1$2>', $html);

        return trim(strip_tags($html)) === '' ? null : $html;
    }
}
