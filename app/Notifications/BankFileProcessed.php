<?php

namespace App\Notifications;

use App\Models\BankFile;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class BankFileProcessed extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public BankFile $bankFile)
    {
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'bank_file_id' => $this->bankFile->id,
            'filename' => $this->bankFile->original_filename,
            'status' => $this->bankFile->status,
            'success_rows' => $this->bankFile->success_rows,
            'rejected_rows' => $this->bankFile->rejected_rows,
        ];
    }
}
