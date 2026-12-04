<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Support\OrderNotifier;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * 総務承認待ちのまま24時間以上たった申請を、総務全員と管理者にメールで知らせる。
 *
 * スケジュールで1時間ごとに動かす（routes/console.php）。
 * 1つの申請につき催促は1回だけ（送ったら orders.affairs_reminded_at を入れる）。
 * 差し戻し→再申請などで総務承認待ちに入り直すと、Order の保存時に印が消えて、また24時間後に1回送る。
 */
#[Signature('orders:remind-pending-affairs')]
#[Description('総務承認待ちのまま24時間以上たった申請を総務と管理者へメールで知らせる')]
class RemindPendingAffairs extends Command
{
    public function handle(): int
    {
        $orders = Order::needsAffairsReminder()
            ->with(['office', 'supplier', 'shippingDestination'])
            ->orderBy('pending_affairs_at')
            ->get();

        if ($orders->isEmpty()) {
            $this->info('催促が必要な申請はありません。');

            return self::SUCCESS;
        }

        OrderNotifier::notifyAffairsApprovalOverdue($orders);

        // 送信に失敗した宛先があっても印は付ける（毎時同じメールが何度も飛ばないように。失敗はログに残る）
        Order::whereKey($orders->modelKeys())->update(['affairs_reminded_at' => now()]);

        $this->info("{$orders->count()} 件の申請について総務へ催促メールを送りました。");

        return self::SUCCESS;
    }
}
