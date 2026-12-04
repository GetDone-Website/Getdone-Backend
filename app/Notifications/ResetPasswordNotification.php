<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ResetPasswordNotification extends Notification
{
    use Queueable;

    public function __construct(public string $token) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = config('app.frontend_url')
            . '/reset-password?token=' . urlencode($this->token)
            . '&email=' . urlencode($notifiable->email);

        return (new MailMessage)
            ->subject('Reset Kata Sandi Akun GetDone')
            ->greeting('Halo, ' . ($notifiable->full_name ?: 'Mahasiswa GetDone') . '!')
            ->line('Kami menerima permintaan untuk mengatur ulang kata sandi akun GetDone Anda.')
            ->action('Atur Ulang Kata Sandi', $url)
            ->line('Tautan ini berlaku selama 60 menit. Jika Anda tidak merasa meminta reset kata sandi, abaikan email ini.');
    }
}
