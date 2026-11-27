<?php

namespace App\Filament\Pages;

use App\Models\AppSetting;
use App\Models\Customer;
use App\Services\RentalReportService;
use Filament\Actions\Action;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

class RentalSettingsPage extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-adjustments-horizontal';
    protected static ?string $navigationGroup = 'Paramètres';
    protected static ?string $navigationLabel = 'Paramètres location';
    protected static ?string $title = 'Paramètres du rapport de location';
    protected static string $view = 'filament.pages.rental-settings-page';

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return auth()->user()->can('page_RentalSettingsPage');
    }

    public function mount(): void
    {
        $customers = RentalReportService::customersByUsage();

        $this->form->fill([
            'coefficient' => RentalReportService::coefficient(),
            'customer_P'  => array_map('strval', $customers['P']),
            'customer_M'  => array_map('strval', $customers['M']),
            'customer_D'  => array_map('strval', $customers['D']),
        ]);
    }

    public function form(Form $form): Form
    {
        // Plusieurs clients par usage ; un même client ne peut être que dans un seul usage
        $customerSelect = fn (string $name, string $label, string $help) => Select::make($name)
            ->label($label)
            ->helperText($help)
            ->multiple()
            ->searchable()
            ->getSearchResultsUsing(fn (string $search) => Customer::query()->where('name', 'like', "%{$search}%")->limit(30)->pluck('name', 'id'))
            ->getOptionLabelsUsing(fn (array $values) => Customer::query()->whereIn('id', $values)->pluck('name', 'id')->all())
            ->rule(fn (Get $get) => function (string $attribute, $value, \Closure $fail) use ($get, $name) {
                $others = collect(['customer_P', 'customer_M', 'customer_D'])
                    ->reject(fn ($field) => $field === $name)
                    ->flatMap(fn ($field) => (array) $get($field))
                    ->map(fn ($id) => (string) $id);
                $both = collect((array) $value)->map(fn ($id) => (string) $id)->intersect($others);
                if ($both->isNotEmpty()) {
                    $fail('Client déjà choisi dans un autre usage : ' . Customer::query()->whereIn('id', $both)->pluck('name')->implode(', ') . '.');
                }
            });

        return $form
            ->statePath('data')
            ->schema([
                Section::make('Amortissement')
                    ->schema([
                        TextInput::make('coefficient')
                            ->label('Coefficient frais généraux et frais de siège')
                            ->helperText('Seuil d\'amortissement = prix de revient HT × coefficient (ex. 1,50).')
                            ->numeric()
                            ->minValue(1)
                            ->step(0.01)
                            ->required(),
                    ]),

                Section::make('Clients dédiés (créés dans Odoo)')
                    ->description('Les commandes de location passées à ces clients sont classées Prêt / Maintenance / Dotation dans le planning ; toutes les autres sont des locations. Plusieurs clients possibles par usage.')
                    ->columns(3)
                    ->schema([
                        $customerSelect('customer_P', 'Prêt (P)', 'Ex. « PRÊT GE »'),
                        $customerSelect('customer_M', 'Maintenance (M)', 'Ex. « MAINTENANCE GE »'),
                        $customerSelect('customer_D', 'Dotations – RP (D)', 'Ex. « DOTATIONS - RP GE »'),
                    ]),
            ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('save')
                ->label('Enregistrer')
                ->action('save'),
        ];
    }

    public function save(): void
    {
        $data = $this->form->getState();

        AppSetting::put(RentalReportService::SETTING_COEFFICIENT, (float) $data['coefficient']);
        // Liste vide enregistrée telle quelle : l'usage n'a alors aucun client dédié
        AppSetting::put(RentalReportService::SETTING_CUSTOMERS, [
            'P' => array_map('intval', $data['customer_P'] ?? []),
            'M' => array_map('intval', $data['customer_M'] ?? []),
            'D' => array_map('intval', $data['customer_D'] ?? []),
        ]);

        Notification::make()->title('Paramètres enregistrés')->success()->send();
    }
}
