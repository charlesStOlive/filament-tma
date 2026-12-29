<?php

namespace CharlesStOlive\FilamentTma\Filament\Resources\Instances\RelationManagers;

use CharlesStOlive\FilamentTma\Filament\Resources\Instances\InstanceResource;
use CharlesStOlive\FilamentTma\Models\HostedUser;
use CharlesStOlive\FilamentTma\Models\Instance;
use CharlesStOlive\FilamentTma\Support\HostedAccounts;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Les personnes d'un client hébergé (docs/ESPACE-EXT.md) : le seul endroit où un compte se rattache à un client. Fermer un
 * compte garde ses messages ; le lien, lui, ne se défait pas ici.
 */
class HostedUsersRelationManager extends RelationManager
{
    protected static string $relationship = 'hostedUsers';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('filament-tma::instances.hosted.accounts.heading');
    }

    /** Qui modifie la fiche gère ses comptes. */
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord->is_hosted && InstanceResource::canEdit($ownerRecord);
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->description(__('filament-tma::instances.hosted.accounts.description'))
            ->modelLabel(__('filament-tma::instances.hosted.accounts.singular'))
            ->modifyQueryUsing(fn ($query) => $query->with('user'))
            ->defaultSort('id')
            ->emptyStateHeading(__('filament-tma::instances.hosted.accounts.empty'))
            ->columns([
                TextColumn::make('user.name')->label(__('filament-tma::instances.hosted.accounts.name')),
                TextColumn::make('user.email')->label(__('filament-tma::instances.hosted.accounts.email')),
                TextColumn::make('state')->label(__('filament-tma::instances.hosted.accounts.state'))->badge()
                    ->state(fn (HostedUser $record): string => $record->disabled_at === null ? __('filament-tma::instances.hosted.accounts.open') : __('filament-tma::instances.hosted.accounts.closed'))
                    ->color(fn (HostedUser $record): string => $record->disabled_at === null ? 'success' : 'gray'),
            ])
            ->headerActions([
                Action::make('addUser')
                    ->label(__('filament-tma::instances.hosted.accounts.add'))
                    ->icon('heroicon-m-user-plus')
                    ->disabled(fn (): bool => ! HostedAccounts::ready())
                    ->tooltip(fn (): ?string => HostedAccounts::ready() ? null : __('filament-tma::instances.hosted.accounts.not_ready'))
                    ->modalDescription(__('filament-tma::instances.hosted.accounts.add_help'))
                    ->schema([
                        TextInput::make('name')->label(__('filament-tma::instances.hosted.accounts.name'))->required()->maxLength(255),
                        TextInput::make('email')->label(__('filament-tma::instances.hosted.accounts.email'))->email()->required()->maxLength(255),
                        Toggle::make('invite')->label(__('filament-tma::instances.hosted.accounts.invite'))->default(true),
                    ])
                    ->action(function (array $data, Action $action): void {
                        /** @var Instance $instance */
                        $instance = $this->getOwnerRecord();

                        try {
                            $account = HostedAccounts::create($instance, $data['name'], $data['email']);
                        } catch (ValidationException $e) {
                            Notification::make()->danger()->title($e->getMessage())->send();
                            $action->halt();
                        }

                        $invited = $data['invite'] && HostedAccounts::invite($account->user);

                        Notification::make()->success()
                            ->title(__('filament-tma::instances.hosted.accounts.added', ['name' => $data['name']]))
                            ->body($invited ? __('filament-tma::instances.hosted.accounts.link_sent', ['email' => $data['email']]) : null)
                            ->send();
                    }),
            ])
            ->recordActions([
                Action::make('sendLink')
                    ->label(__('filament-tma::instances.hosted.accounts.send_link'))
                    ->icon('heroicon-m-envelope')
                    ->visible(fn (HostedUser $record): bool => $record->disabled_at === null && HostedAccounts::ready())
                    ->requiresConfirmation()
                    ->modalDescription(fn (HostedUser $record): string => __('filament-tma::instances.hosted.accounts.send_link_confirm', ['email' => $record->user->email]))
                    ->action(function (HostedUser $record): void {
                        $sent = HostedAccounts::invite($record->user);

                        Notification::make()
                            ->{$sent ? 'success' : 'warning'}()
                            ->title($sent ? __('filament-tma::instances.hosted.accounts.link_sent', ['email' => $record->user->email]) : __('filament-tma::instances.hosted.accounts.link_throttled'))
                            ->send();
                    }),
                Action::make('close')
                    ->label(__('filament-tma::instances.hosted.accounts.close'))
                    ->icon('heroicon-m-lock-closed')
                    ->color('danger')
                    ->visible(fn (HostedUser $record): bool => $record->disabled_at === null)
                    ->requiresConfirmation()
                    ->modalDescription(fn (HostedUser $record): string => __('filament-tma::instances.hosted.accounts.close_confirm', ['name' => $record->user->name]))
                    ->action(fn (HostedUser $record) => $record->update(['disabled_at' => now()])),
                Action::make('reopen')
                    ->label(__('filament-tma::instances.hosted.accounts.reopen'))
                    ->icon('heroicon-m-lock-open')
                    ->color('gray')
                    ->visible(fn (HostedUser $record): bool => $record->disabled_at !== null)
                    ->action(fn (HostedUser $record) => $record->update(['disabled_at' => null])),
            ]);
    }
}
