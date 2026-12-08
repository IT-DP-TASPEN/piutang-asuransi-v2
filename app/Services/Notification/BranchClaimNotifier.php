<?php

namespace App\Services\Notification;

use App\Filament\Resources\InsuranceReceivables\InsuranceReceivableResource;
use App\Models\InsuranceReceivable;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification;

/**
 * Tells the receivable's branch (KC: branch_maker and branch_approver) about a claim event, over WhatsApp and the
 * Filament bell. Returns the channels actually used.
 */
class BranchClaimNotifier
{
    public const CHANNEL_WHATSAPP = 'whatsapp';

    public const CHANNEL_DATABASE = 'database';

    public function __construct(
        private readonly QueuedWhatsAppDispatcher $whatsApp,
    ) {}

    /**
     * @return list<string>
     */
    public function notify(InsuranceReceivable $receivable, string $type, string $title, string $body): array
    {
        $users = User::query()
            ->where('branch_office_id', $receivable->branch_office_id)
            ->whereHas('roles', fn ($query) => $query->whereIn('name', ['branch_maker', 'branch_approver']))
            ->get();

        if ($users->isEmpty()) {
            return [];
        }

        $url = InsuranceReceivableResource::getUrl('view', ['record' => $receivable]);
        $channels = [];

        $notification = Notification::make()
            ->title($title)
            ->body($body)
            ->warning()
            ->actions([Action::make('view')->label('Lihat piutang')->url($url)])
            ->toDatabase();

        // Written now, not queued, so the bell does not depend on a queue worker.
        $users->each(fn (User $user) => $user->notifyNow($notification));
        $channels[] = self::CHANNEL_DATABASE;

        $phones = $users->pluck('phone_number')->filter(fn (?string $phone): bool => filled($phone))->unique();

        foreach ($phones as $phone) {
            $this->whatsApp->dispatch($phone, "*{$title}*\n\n{$body}\n\n{$url}", ['type' => $type]);
        }

        if ($phones->isNotEmpty()) {
            $channels[] = self::CHANNEL_WHATSAPP;
        }

        return $channels;
    }
}
