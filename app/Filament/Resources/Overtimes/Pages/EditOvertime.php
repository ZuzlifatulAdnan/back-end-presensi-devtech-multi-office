<?php

namespace App\Filament\Resources\Overtimes\Pages;

use App\Filament\Resources\Overtimes\OvertimeResource;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\Notification as PushNotification;

class EditOvertime extends EditRecord
{
    protected static string $resource = OvertimeResource::class;

    private string $statusBeforeSave = '';

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $originalStatus = $this->record->status;

        // Jika status berubah dari pending ke approved/rejected
        if ($originalStatus === 'pending' && in_array($data['status'], ['approved', 'rejected'])) {
            $data['approved_at'] = now();
            $data['approved_by'] = Auth::id();
        }

        return $data;
    }

    protected function beforeSave(): void
    {
        // Saved after the update, so getOriginal() would already hold the new status.
        $this->statusBeforeSave = $this->record->status;
    }

    protected function afterSave(): void
    {
        $newStatus = $this->record->status;
        $statusText = ($newStatus === 'approved')
            ? 'disetujui'
            : (($newStatus === 'rejected')
                ? 'ditolak'
                : 'Menunggu');

        if ($this->statusBeforeSave !== $newStatus && in_array($newStatus, ['approved', 'rejected'], true)) {
            $this->sendPushNotification($statusText);
        }

        Notification::make()
            ->title('Lembur '.ucfirst($statusText))
            ->body("Lembur untuk {$this->record->user->name} telah {$statusText}.")
            ->success()
            ->send();
    }

    private function sendPushNotification(string $statusText): void
    {
        $token = $this->record->user?->fcm_token;

        if (! $token) {
            return;
        }

        $pushNotification = PushNotification::create(
            'Status Izin',
            "Lembur untuk {$this->record->user->name} telah {$statusText}."
        );

        try {
            app(Messaging::class)->send(
                CloudMessage::withTarget('token', $token)->withNotification($pushNotification)
            );
        } catch (\Throwable $exception) {
            Log::warning('Gagal mengirim notifikasi FCM lembur', [
                'overtime_id' => $this->record->id,
                'exception' => $exception,
            ]);
        }
    }
}
