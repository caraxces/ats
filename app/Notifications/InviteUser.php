<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class InviteUser extends Notification
{
    public function __construct(public string $token) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public static function url(string $token, string $email): string
    {
        return url('/accept-invite?'.http_build_query(['token' => $token, 'email' => $email]));
    }

    public static function hours(): int
    {
        return (int) round(config('auth.passwords.invites.expire') / 60);
    }

    public const SUBJECT = 'Mời tham gia Helidirect HR';

    /** Cùng nội dung, dạng chữ thường — để gửi qua Gmail của HR. */
    public static function text(string $name, string $url): string
    {
        return "Chào {$name},\n\nBạn được mời sử dụng hệ thống Quản lý nhân sự Helidirect.\n"
            ."Mở link dưới đây để đặt mật khẩu và kích hoạt tài khoản:\n\n{$url}\n\n"
            .'Link dùng được một lần và hết hạn sau '.self::hours()." giờ. Nếu hết hạn, nhờ phòng Nhân sự gửi lại lời mời.\n\nHelidirect HR";
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = self::url($this->token, $notifiable->email);
        $hours = self::hours();

        return (new MailMessage)
            ->subject(self::SUBJECT)
            ->greeting('Chào '.$notifiable->name.',')
            ->line('Bạn được mời sử dụng hệ thống Quản lý nhân sự Helidirect.')
            ->line('Bấm nút dưới đây để đặt mật khẩu và kích hoạt tài khoản.')
            ->action('Đặt mật khẩu', $url)
            ->line("Link dùng được một lần và hết hạn sau {$hours} giờ. Nếu hết hạn, nhờ phòng Nhân sự gửi lại lời mời.")
            ->salutation('Helidirect HR');
    }
}
