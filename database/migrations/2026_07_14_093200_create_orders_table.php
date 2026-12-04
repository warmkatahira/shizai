<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 発注申請テーブル（ヘッダー）。2段階承認（所長→総務）と総務の特例承認に対応。
     * status: pending_manager=所長承認待ち / pending_affairs=総務承認待ち / ordered=発注済 / rejected=却下
     *
     * 1申請＝1業者。業者を選び、その業者の資材だけを申請する（発注書も1申請1枚）。
     *
     * 総務が承認すると「発注待ち」になり、発注書をダウンロードした時点で「発注済」になる
     * （＝実際に業者へ発注したタイミングでステータスが進む）。
     */
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('office_id')->constrained('offices')->comment('発注元の営業所');
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->nullOnDelete()->comment('発注先の業者');
            // 納入先。通常は発注元の営業所へ届けるので null。
            // 客先や他社の倉庫など、自営業所以外へ直接送る（＝直送）ときだけ直送先マスタを指す。
            // 外部キーは create_shipping_destinations_table 側で張る
            // （orders が shipping_destinations より先に作られるので、列だけここに用意する）
            $table->unsignedBigInteger('shipping_destination_id')->nullable()
                ->comment('直送先（null＝発注元の営業所へ納入）');
            $table->foreignId('requested_by')->constrained('users')->comment('申請したログインアカウント');
            // 営業所のアカウントは共通で使い回すため、実際の申請者の氏名を別に持つ
            $table->string('requester_name')->nullable()->comment('発注者の氏名（手入力）');
            $table->string('status')->default('pending_manager')
                ->comment('状態: pending_manager/pending_affairs/pending_order/ordered/rejected');

            // 所長承認
            $table->foreignId('manager_approved_by')->nullable()->constrained('users')->nullOnDelete()->comment('所長承認者');
            $table->timestamp('manager_approved_at')->nullable()->comment('所長承認日時');
            // 所長が承認時に残す、この発注に対するコメント（任意）
            $table->text('manager_comment')->nullable()->comment('所長承認時のコメント（この発注に対するもの）');
            // 所長が承認時に希望納期を変えたときの「変更前 → 変更後」（例：2026/10/20 → 最短）。経緯の記録
            $table->string('manager_delivery_change')->nullable()->comment('所長による希望納期の変更内容');

            $table->text('note')->nullable()->comment('申請者メモ（社内用。発注書には印字しない）');
            $table->text('supplier_note')->nullable()->comment('業者への連絡事項（発注書の備考欄に印字する）');
            $table->date('desired_delivery_date')->nullable()->comment('希望納期（発注書に印字）');
            // 希望納期を「最短」にしたとき true（このとき desired_delivery_date は null）
            $table->boolean('is_delivery_asap')->default(false)->comment('希望納期＝最短');

            // 総務承認待ちになった日時。所長承認・所長本人の申請・再申請のどれで入ったかに関係なく、
            // ここから24時間たっても総務が動いていなければ総務へ催促メールを送る（orders:remind-pending-affairs）。
            // 値は Order の保存時に自動で入る（status が pending_affairs に変わったとき）
            $table->timestamp('pending_affairs_at')->nullable()->comment('総務承認待ちになった日時');
            // 上の催促メールを送った日時。1回送ったら同じ申請には送らない（再び総務承認待ちになると消える）
            $table->timestamp('affairs_reminded_at')->nullable()->comment('総務承認待ちの催促メールを送った日時');

            // 総務の確認・発注
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete()->comment('総務の確認者');
            $table->timestamp('reviewed_at')->nullable()->comment('総務が承認した日時');

            // 発注書を出した時点で「発注済」になる（＝実際に業者へ発注した日）
            $table->foreignId('ordered_by')->nullable()->constrained('users')->nullOnDelete()->comment('発注書を出した人');
            $table->timestamp('ordered_at')->nullable()->comment('発注日（発注書を出した日）');

            // 総務による特例承認（所長承認を飛ばした場合）
            $table->boolean('is_special_approval')->default(false)->comment('総務の特例承認フラグ');
            $table->text('special_reason')->nullable()->comment('特例承認の理由');

            // 却下（＝そこで終了。再申請はできない）
            $table->text('reject_reason')->nullable()->comment('却下理由');
            $table->foreignId('rejected_by')->nullable()->constrained('users')->nullOnDelete()->comment('却下者（所長・総務のどちらか）');

            // 差し戻し（＝申請者まで戻して直させる）。再申請すると承認は最初からやり直しになるが、
            // 「なぜ差し戻されたか」は経緯として残したいので、この3列は再申請後も消さない
            $table->foreignId('returned_by')->nullable()->constrained('users')->nullOnDelete()->comment('差し戻した人（所長・総務のどちらか）');
            $table->timestamp('returned_at')->nullable()->comment('差し戻した日時');
            $table->text('return_reason')->nullable()->comment('差し戻しの理由');

            // 発注後メモ。業者へ発注したあとに言われたこと等の自由記入。
            // 更新できるのは総務・管理者だけだが、閲覧は全員できる。
            // 複数人で編集しうるので、最後に更新した人と日時も持つ
            $table->text('post_order_note')->nullable()->comment('発注後メモ（総務・管理者が更新、閲覧は全員）');
            $table->foreignId('post_order_note_updated_by')->nullable()->constrained('users')->nullOnDelete()->comment('発注後メモを最後に更新した人');
            $table->timestamp('post_order_note_updated_at')->nullable()->comment('発注後メモを最後に更新した日時');

            $table->timestamps();

            // 集計（/reports）は「発注済 × 発注日の期間」で絞るので、その複合インデックス
            $table->index(['status', 'ordered_at']);
            // 発注申請一覧（/orders）は「営業所 × 申請日の期間」で絞り、申請日の新しい順に並べる
            $table->index(['office_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
