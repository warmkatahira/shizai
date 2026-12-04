<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 既存のDB（本番）に、総務承認待ちの催促メール用の列を足す。
     *
     * 列の定義そのものは create_orders_table にある（1テーブル1ファイルの規約）。
     * あちらは既存のDBではもう実行済みで効かないので、列が無いときだけここで足す。
     * 新しく作ったDBでは create_orders_table が列を作っているので、ここでは何もしない。
     */
    public function up(): void
    {
        if (Schema::hasColumn('orders', 'pending_affairs_at')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('pending_affairs_at')->nullable()->after('manager_delivery_change')
                ->comment('総務承認待ちになった日時');
            $table->timestamp('affairs_reminded_at')->nullable()->after('pending_affairs_at')
                ->comment('総務承認待ちの催促メールを送った日時');
        });

        // いま総務承認待ちの申請に、待ち始めた日時を入れておく。
        // 所長承認を経たものは所長承認日時、所長本人の申請は最後に更新された日時（＝申請・再申請した日時）
        DB::table('orders')
            ->where('status', 'pending_affairs')
            ->update(['pending_affairs_at' => DB::raw('COALESCE(manager_approved_at, updated_at)')]);
    }

    /**
     * 戻さない。列は create_orders_table の定義なので、ここで消すと
     * 新しいDBでも create_orders_table が作った列まで消えてしまう。
     */
    public function down(): void
    {
        //
    }
};
