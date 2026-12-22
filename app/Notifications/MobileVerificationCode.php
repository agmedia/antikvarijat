<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class MobileVerificationCode extends Notification
{
    public string $code;

    public function __construct(string $code)
    {
        $this->code = $code;
    }

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        $en = app()->isLocale('en');

        return (new MailMessage())
            ->subject($en ? 'Biblos email verification' : 'Biblos potvrda e-mail adrese')
            ->greeting($en ? 'Hello!' : 'Poštovani,')
            ->line($en ? 'Enter this code in the Biblos app within 10 minutes.' : 'Unesite ovaj kod u aplikaciju Biblos u roku od 10 minuta.')
            ->line($this->code)
            ->line($en ? 'Ignore this email if you did not request a code.' : 'Ako niste zatražili kod, zanemarite ovu poruku.')
            ->salutation('Antikvarijat Biblos');
    }
}
