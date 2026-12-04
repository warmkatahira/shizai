<?php

namespace App\Notifications;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;

/**
 * 総務へ「総務承認待ちのまま24時間以上たった申請があります」と催促するメール。
 *
 * 1回のチェックで見つかった申請をまとめて1通にする（件数ぶんメールが届かないように）。
 */
class AffairsApprovalOverdueNotification extends Notification
{
    use Queueable;

    /** @param  Collection<int, Order>  $orders */
    public function __construct(public Collection $orders) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $hours = Order::AFFAIRS_REMIND_AFTER_HOURS;

        $mail = (new MailMessage)
            ->subject("【資材発注】総務承認待ちのまま{$hours}時間以上たった申請があります（{$this->orders->count()}件）")
            ->greeting("{$notifiable->name} さん")
            ->line("次の発注申請が、総務承認待ちになってから{$hours}時間以上たっています。");

        foreach ($this->orders as $order) {
            $mail->line(sprintf(
                '・[#%d](%s)　%s　%s　（%s から待ち／希望納期：%s）',
                $order->id,
                route('orders.show', $order),
                $order->office->name,
                $order->supplier?->name ?? '（業者なし）',
                $order->pending_affairs_at->format('Y/m/d H:i'),
                $order->deliveryText() ?? '未指定',
            ));
        }

        return $mail
            ->action('総務承認待ちの申請を確認する', route('orders.index', ['status' => Order::STATUS_PENDING_AFFAIRS, 'date_from' => '', 'date_to' => '']))
            ->line('内容をご確認のうえ、承認・差し戻し・却下のいずれかをお願いします。');
    }
}
