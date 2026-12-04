<?php

namespace Database\Seeders;

use App\Models\Material;
use App\Models\Office;
use App\Models\Order;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * 動作確認用の発注申請データ（12件）。
 *
 * 実際の申請と同じルールで作る：
 * - 1申請＝1業者。明細はその業者の資材だけ
 * - 数量は最低ロット以上
 * - 明細は申請時点の資材情報をスナップショット保存
 *
 * ステータスは6種類（所長承認待ち・総務承認待ち・発注待ち・発注済・差し戻し・却下）を網羅し、
 * 発注済は当月と先月に散らしてあるので集計画面の動作も確認できる。
 *
 * OfficeSeeder / UserSeeder / MaterialSeeder より後に実行すること。
 */
class OrderSeeder extends Seeder
{
    /**
     * [営業所コード, 業者名, 発注者の氏名, ステータス, 何日前か(発注済/却下のみ), 業者への連絡事項]
     * 明細はその業者の資材から自動で選ぶ。
     */
    private const ORDERS = [
        ['1st', 'セッツカートン', '里本 佳隆', Order::STATUS_ORDERED, 40, '送状備考欄に「ラッド分」と明記お願いします。'],
        ['3rd', 'イクソブ', '杉本 健一', Order::STATUS_ORDERED, 35, null],
        ['1st', 'フレックス', '山田 太郎', Order::STATUS_ORDERED, 12, '分納可。'],
        ['2nd', 'アイセカンド', '曽根田 裕也', Order::STATUS_ORDERED, 9, null],
        ['LS', '共立', '大森 幸子', Order::STATUS_ORDERED, 6, '名入れの版は前回と同じもので。'],
        ['LP', 'フレックス', '金子 直樹', Order::STATUS_ORDERED, 3, null],
        ['HR', 'セッツカートン', '中村 亮', Order::STATUS_PENDING_AFFAIRS, null, null],
        ['LP', 'アイセカンド', '金子 直樹', Order::STATUS_PENDING_ORDER, null, null],
        ['2nd', 'セッツカートン', '佐藤 美咲', Order::STATUS_PENDING_MANAGER, null, null],
        ['IMP', 'アイセカンド', '高橋 一郎', Order::STATUS_PENDING_MANAGER, null, '午前中の納品でお願いします。'],
        ['LC', 'フレックス', '小林 慎', Order::STATUS_REJECTED, 5, null],
        ['LS', 'フレックス', '大森 幸子', Order::STATUS_RETURNED, null, null],
    ];

    /**
     * 承認者・発注者・却下者・差し戻し者に使わない総務のログインID。
     * 大泉さんは承認業務を担当しないため、テストデータでも担当者にしない。
     */
    private const NON_REVIEWER_AFFAIRS = ['ooizumi'];

    public function run(): void
    {
        $affairs = User::where('role', User::ROLE_GENERAL_AFFAIRS)
            ->whereNotIn('login_id', self::NON_REVIEWER_AFFAIRS)
            ->orderBy('id')
            ->get();

        foreach (self::ORDERS as $i => [$officeCode, $supplierName, $requesterName, $status, $daysAgo, $supplierNote]) {
            $office = Office::where('code', $officeCode)->firstOrFail();
            $supplier = Supplier::where('name', $supplierName)->firstOrFail();

            // 申請用アカウント（営業所で共通のもの）から申請したことにする
            $account = User::where('office_id', $office->id)->where('is_manager', false)->firstOrFail();
            $manager = User::where('office_id', $office->id)->where('is_manager', true)->firstOrFail();
            $reviewer = $affairs[$i % $affairs->count()];

            // その業者の資材を2〜3件選ぶ
            $materials = Material::with(['category', 'supplier'])
                ->where('supplier_id', $supplier->id)
                ->where('is_active', true)
                ->orderBy('id')
                ->take($i % 2 === 0 ? 3 : 2)
                ->get();

            // 発注日（発注書を出した日）。総務の承認はその前日という想定
            $orderedAt = $daysAgo === null ? null : now()->subDays($daysAgo);
            $reviewedAt = $orderedAt?->copy()->subDay();

            $order = Order::create([
                'office_id' => $office->id,
                'supplier_id' => $supplier->id,
                'requested_by' => $account->id,
                'requester_name' => $requesterName,
                'status' => $status,
                'supplier_note' => $supplierNote,
                'desired_delivery_date' => ($orderedAt ?? now())->copy()->addDays(7),

                // 所長承認待ち以外は、所長の承認が済んでいる
                'manager_approved_by' => $status === Order::STATUS_PENDING_MANAGER ? null : $manager->id,
                'manager_approved_at' => $status === Order::STATUS_PENDING_MANAGER ? null : ($reviewedAt ?? now())->copy()->subDay(),

                // 総務承認待ちは所長承認の時点から待っている（24時間を過ぎているので催促メールの対象になる）
                'pending_affairs_at' => $status === Order::STATUS_PENDING_AFFAIRS ? now()->subDay() : null,

                // 発注待ち・発注済は総務の承認が済んでいる
                'reviewed_by' => in_array($status, [Order::STATUS_PENDING_ORDER, Order::STATUS_ORDERED], true) ? $reviewer->id : null,
                'reviewed_at' => $status === Order::STATUS_ORDERED ? $reviewedAt : ($status === Order::STATUS_PENDING_ORDER ? now()->subDay() : null),

                // 発注済は発注書を出している（＝実際に業者へ発注した）
                'ordered_by' => $status === Order::STATUS_ORDERED ? $reviewer->id : null,
                'ordered_at' => $status === Order::STATUS_ORDERED ? $orderedAt : null,

                // 却下は総務が理由付きで却下したことにする（却下されたらそこで終了）
                'rejected_by' => $status === Order::STATUS_REJECTED ? $reviewer->id : null,
                'reject_reason' => $status === Order::STATUS_REJECTED ? '在庫がまだ残っているため、次月にまとめて発注してください。' : null,

                // 差し戻しは総務が理由付きで申請者に戻したことにする（申請者が修正して再申請できる）
                'returned_by' => $status === Order::STATUS_RETURNED ? $reviewer->id : null,
                'returned_at' => $status === Order::STATUS_RETURNED ? now()->subDay() : null,
                'return_reason' => $status === Order::STATUS_RETURNED ? '数量が前回の倍になっています。必要数を確認して直してから再申請してください。' : null,
            ]);

            foreach ($materials as $n => $material) {
                // 最低ロット以上にする（ロット未設定なら適当な数量）
                $lot = $material->min_lot_qty;
                $quantity = $lot ? $lot * ($n + 1) : 100 * ($n + 1);

                // 実際の申請と同じスナップショットの作り方をする
                $order->items()->create(
                    $material->toOrderItemSnapshot() + ['quantity' => $quantity],
                );
            }
        }
    }
}
