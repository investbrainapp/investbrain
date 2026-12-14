<?php

declare(strict_types=1);

namespace App\Livewire\Tables;

use App\Actions\Alert\DeleteAlert;
use App\Actions\Alert\UpdateAlert;
use App\Models\Alert;
use App\Support\Ai;
use App\Traits\Toast;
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
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

class AlertsTable extends Component implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use InteractsWithTable;
    use Toast;

    /**
     * The alert waiting on the delete confirmation.
     */
    #[Locked]
    public ?string $deletingAlertId = null;

    public bool $confirmingAlertDeletion = false;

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
                    ->options(collect([Alert::TYPE_PRICE, Alert::TYPE_PORTFOLIO, Alert::TYPE_AI_WATCH])
                        // AI watches are only listed when AI is on or someone still has one
                        ->filter(fn (string $type) => $type !== Alert::TYPE_AI_WATCH || Ai::enabled() || Alert::myAlerts()->ofType(Alert::TYPE_AI_WATCH)->exists())
                        ->mapWithKeys(fn (string $type) => [$type => Alert::typeLabel($type)])
                        ->all()),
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
                    // an AI watch can't be turned on while AI is off; the status column says why
                    ->disabled(fn (Alert $record) => $record->type === Alert::TYPE_AI_WATCH && ! $record->enabled && ! Ai::enabled())
                    ->updateStateUsing(function (Alert $record, bool $state) {
                        try {
                            return app(UpdateAlert::class)->handle($record, ['enabled' => $state])->enabled;
                        } catch (ValidationException $e) {
                            $this->error($e->validator->errors()->first());

                            return $record->enabled;
                        }
                    }),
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
                    ->action(function (Alert $record): void {
                        $this->deletingAlertId = $record->id;
                        $this->confirmingAlertDeletion = true;
                    }),
            ])
            // the table opens on alerts that are on, so a user whose alerts are all off still has some
            ->emptyStateHeading(fn (): string => $this->hasAnyAlerts() ? __('No alerts match these filters') : __('No alerts yet'))
            ->emptyStateDescription(fn (): string => $this->hasAnyAlerts()
                ? __('Clear the filters to see all your alerts.')
                : __('Create an alert to hear about it when a price or portfolio crosses a line.'))
            ->paginated([25, 50, 100])
            ->stackedOnMobile();
    }

    public function deleteAlert(DeleteAlert $deleteAlert): void
    {
        $alert = Alert::find($this->deletingAlertId);

        if ($alert) {
            $deleteAlert->handle($alert);
        }

        $this->deletingAlertId = null;
        $this->confirmingAlertDeletion = false;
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

            <x-ui.confirmation-modal key="confirm-alert-deletion-modal" wire:model.live="confirmingAlertDeletion">
                <x-slot name="title">
                    {{ __('Delete alert') }}
                </x-slot>

                <x-slot name="content">
                    {{ __('This alert and its history will be deleted. This can\'t be undone.') }}
                </x-slot>

                <x-slot name="footer">
                    <x-ui.button class="btn-outline" wire:click="$toggle('confirmingAlertDeletion')" wire:loading.attr="disabled">
                        {{ __('Cancel') }}
                    </x-ui.button>

                    <x-ui.button class="ms-3 btn-error text-white" wire:click="deleteAlert" wire:loading.attr="disabled">
                        {{ __('Delete alert') }}
                    </x-ui.button>
                </x-slot>
            </x-ui.confirmation-modal>
        </div>
        HTML;
    }
}
