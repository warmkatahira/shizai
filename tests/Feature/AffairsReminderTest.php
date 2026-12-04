<?php

namespace Tests\Feature;

use App\Models\Office;
use App\Models\Order;
use App\Models\User;
use App\Notifications\AffairsApprovalOverdueNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * 総務承認待ちのまま24時間以上たった申請を総務へ催促する（orders:remind-pending-affairs）。
 */
class AffairsReminderTest extends TestCase
{
    use RefreshDatabase;

    private Office $office;

    private User $requester;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();

        $this->office = Office::create(['name' => 'テスト営業所', 'code' => 'TEST']);
        $this->requester = $this->user('applicant', User::ROLE_SALES, null, $this->office->id);
    }

    private function user(string $loginId, string $role, ?string $email = null, ?int $officeId = null): User
    {
        return User::create([
            'name' => $loginId,
            'login_id' => $loginId,
            'email' => $email,
            'role' => $role,
            'office_id' => $officeId,
            'password' => Hash::make('password'),
            'is_active' => true,
        ]);
    }

    private function order(string $status = Order::STATUS_PENDING_AFFAIRS): Order
    {
        return Order::create([
            'office_id' => $this->office->id,
            'requested_by' => $this->requester->id,
            'requester_name' => 'テスト',
            'status' => $status,
            'is_delivery_asap' => true,
        ]);
    }

    public function test_総務承認待ちになった日時が自動で入る(): void
    {
        $this->travelTo(now()->startOfMinute());
        $order = $this->order(Order::STATUS_PENDING_MANAGER);
        $this->assertNull($order->pending_affairs_at);

        $order->update(['status' => Order::STATUS_PENDING_AFFAIRS]);
        $this->assertTrue($order->fresh()->pending_affairs_at->equalTo(now()));
    }

    public function test_24時間たった申請だけ総務と管理者へ1回だけ送る(): void
    {
        $affairs = $this->user('affairs', User::ROLE_GENERAL_AFFAIRS, 'affairs@example.com');
        $noMail = $this->user('affairs2', User::ROLE_GENERAL_AFFAIRS);
        $admin = $this->user('admin', User::ROLE_ADMIN, 'admin@example.com');
        $manager = $this->user('manager', User::ROLE_SALES, 'manager@example.com', $this->office->id);

        $old = $this->order();
        $this->travel(1)->hours();
        $fresh = $this->order();
        $this->travel(23)->hours(); // $old は24時間、$fresh は23時間

        $this->artisan('orders:remind-pending-affairs')->assertSuccessful();

        Notification::assertSentTo($affairs, AffairsApprovalOverdueNotification::class,
            fn ($n) => $n->orders->modelKeys() === [$old->id]);
        Notification::assertNotSentTo($noMail, AffairsApprovalOverdueNotification::class);
        Notification::assertSentTo($admin, AffairsApprovalOverdueNotification::class);
        Notification::assertNotSentTo($manager, AffairsApprovalOverdueNotification::class);
        $this->assertNotNull($old->fresh()->affairs_reminded_at);
        $this->assertNull($fresh->fresh()->affairs_reminded_at);

        // 1時間後：$old は送信済みなので、$fresh だけ
        $this->travel(1)->hours();
        $this->artisan('orders:remind-pending-affairs')->assertSuccessful();
        Notification::assertSentToTimes($affairs, AffairsApprovalOverdueNotification::class, 2);
        Notification::assertSentTo($affairs, AffairsApprovalOverdueNotification::class,
            fn ($n) => $n->orders->modelKeys() === [$fresh->id]);
    }

    public function test_総務承認待ちから進んだ申請には送らない(): void
    {
        $this->user('affairs', User::ROLE_GENERAL_AFFAIRS, 'affairs@example.com');
        $order = $this->order();
        $order->update(['status' => Order::STATUS_PENDING_ORDER]);
        $this->travel(25)->hours();

        $this->artisan('orders:remind-pending-affairs')->assertSuccessful();
        Notification::assertNothingSent();
    }

    public function test_総務承認待ちに入り直すと催促もやり直す(): void
    {
        $order = $this->order();
        $order->update(['affairs_reminded_at' => now()]);

        $order->update(['status' => Order::STATUS_RETURNED]);
        $order->update(['status' => Order::STATUS_PENDING_AFFAIRS]);

        $this->assertNull($order->fresh()->affairs_reminded_at);
    }
}
