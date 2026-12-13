<?php

declare(strict_types=1);

namespace App\Livewire\Tables;

use App\Actions\Alert\DeleteAlert;
use App\Actions\Alert\UpdateAlert;
use App\Models\Alert;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Support\Contracts\TranslatableContentDriver;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\On;
use Livewire\Component;

class AlertsTable extends Component implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use InteractsWithTable;

    public function makeFilamentTranslatableContentDriver(): ?TranslatableContentDriver
    {
        return null;
    }

    /**
     * Show alerts saved in the alert form.
     */
    #[On('alert-saved')]
    public function refreshAlerts(): void
    {
        $this->resetTable();
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(
                Alert::query()
                    ->myAlerts()
                    ->with(['portfolio', 'marketData', 'user'])
            )
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('enabled')
                    ->label(__('Status'))
                    ->options([
                        '1' => __('On'),
                        '0' => __('Off'),
                    ])
                    ->default('1'),
                SelectFilter::make('type')
                    ->label(__('Type'))
                    ->options([
                        Alert::TYPE_PRICE => Alert::typeLabel(Alert::TYPE_PRICE),
                        Alert::TYPE_PORTFOLIO => Alert::typeLabel(Alert::TYPE_PORTFOLIO),
                        Alert::TYPE_AI_WATCH => Alert::typeLabel(Alert::TYPE_AI_WATCH),
                    ]),
                SelectFilter::make('delivers_to')
                    ->label(__('Delivers to'))
                    ->options([
                        'email' => __('Email'),
                        'webhook' => __('Webhook'),
                    ])
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'email' => $query->where('options->notify_email', true),
                        'webhook' => $query->whereNotNull('options->webhook_url'),
                        default => $query,
                    }),
            ])
            ->deferFilters(false)
            ->columns([
                TextColumn::make('description')
                    ->label(__('Alert'))
                    ->state(fn (Alert $record) => $record->description())
                    ->description(fn (Alert $record) => $record->behaviour())
                    ->weight('medium')
                    ->wrap()
                    ->extraAttributes(['class' => 'min-w-56'])
                    ->searchable(query: fn (Builder $query, string $search) => $query->where(function (Builder $query) use ($search) {
                        $query->where('symbol', 'like', "%{$search}%")
                            ->orWhere('prompt', 'like', "%{$search}%")
                            ->orWhereHas('portfolio', fn (Builder $query) => $query->where('title', 'like', "%{$search}%"));
                    })),
                TextColumn::make('type')
                    ->label(__('Type'))
                    ->badge()
                    ->color('gray')
                    ->formatStateUsing(fn (string $state) => Alert::typeLabel($state)),
                TextColumn::make('delivers_to')
                    ->label(__('Delivers to'))
                    ->state(fn (Alert $record) => $record->deliveryLabel()),
                TextColumn::make('last_fired_at')
                    ->label(__('Last fired'))
                    ->since()
                    ->placeholder(__('Never'))
                    ->sortable(),
                ToggleColumn::make('enabled')
                    ->label(__('On'))
                    ->updateStateUsing(fn (Alert $record, bool $state) => app(UpdateAlert::class)->handle($record, ['enabled' => $state])->enabled),
                TextColumn::make('off_reason')
                    ->label(__('Status'))
                    ->state(fn (Alert $record) => $record->offReasonLabel())
                    ->color('warning')
                    ->size('sm')
                    ->placeholder(''),
            ])
            ->recordActions([
                Action::make('edit')
                    ->label(__('Edit'))
                    ->icon('heroicon-o-pencil')
                    ->iconButton()
                    ->action(fn (Alert $record) => $this->dispatch('edit-alert', alertId: $record->id)),
                Action::make('delete')
                    ->label(__('Delete'))
                    ->icon('heroicon-o-trash')
                    ->iconButton()
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(__('Delete alert'))
                    ->modalDescription(__('This alert and its history will be deleted. This can\'t be undone.'))
                    ->action(fn (Alert $record) => app(DeleteAlert::class)->handle($record)),
            ])
            // the table opens on alerts that are on, so a user whose alerts are all off still has some
            ->emptyStateHeading(fn (): string => $this->hasAnyAlerts() ? __('No alerts match these filters') : __('No alerts yet'))
            ->emptyStateDescription(fn (): string => $this->hasAnyAlerts()
                ? __('Clear the filters to see all your alerts.')
                : __('Create an alert to hear about it when a price or portfolio crosses a line.'))
            ->paginated([25, 50, 100])
            ->stackedOnMobile();
    }

    protected function hasAnyAlerts(): bool
    {
        return Alert::myAlerts()->exists();
    }

    public function render(): string
    {
        return <<<'HTML'
        <div>
            {{ $this->table }}
        </div>
        HTML;
    }
}
