<?php

namespace Tests\Feature\Notices;

use App\Models\Party;
use App\Models\PartyContact;
use App\Models\PartyNotice;
use App\Models\User;
use App\Security\Roles;
use App\Services\Notices\NoticeService;
use App\Support\Text;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsReference;
use Tests\TestCase;

/**
 * S7 (spec §5.10, §5): what the system tells a client, supplier or agent is written in their
 * language, kept, opened in WhatsApp or email with the words filled in, and marked sent or
 * cancelled; nothing else about it changes. Who sees it follows the data rules of spec §6.
 */
class PartyNoticesTest extends TestCase
{
    use RefreshDatabase, SeedsReference;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->manager = User::factory()->create(['locale' => 'en'])->assignRole(Roles::MANAGER);
    }

    private function notify(Party $party, ?string $key = null): PartyNotice
    {
        return app(NoticeService::class)->notify($party, 'goods_received', Text::of('Goods received'), null, $key);
    }

    public function test_a_notice_is_in_the_partys_language_and_opens_in_whatsapp(): void
    {
        $client = Party::factory()->client()->create();
        PartyContact::query()->create(['party_id' => $client->id, 'name' => 'Ahmad', 'whatsapp' => '+966 50 123 4567', 'is_primary' => true]);
        $supplier = Party::factory()->supplier()->create();
        $english = Party::factory()->client()->create(['language' => 'en']);

        $this->assertSame('ar', $this->notify($client)->locale);
        $this->assertSame('zh_CN', $this->notify($supplier)->locale);
        $this->assertSame('en', $this->notify($english)->locale);

        $this->actingAs($this->manager)->get(route('notices.index'))->assertOk()
            ->assertSee('https://wa.me/966501234567?text='.rawurlencode(__('Goods received', [], 'ar')), false)
            ->assertSee(__('Goods received', [], 'zh_CN'));
    }

    public function test_one_notice_per_event_and_it_is_sent_or_cancelled_never_changed(): void
    {
        $client = Party::factory()->client()->create();
        $first = $this->notify($client, 'goods_received:1');
        $this->assertTrue($this->notify($client, 'goods_received:1')->is($first));
        $this->assertSame(1, PartyNotice::query()->count());

        $this->actingAs($this->manager)->post(route('notices.sent', $first), ['channel' => 'whatsapp'])->assertRedirect();
        $this->assertSame('whatsapp', $first->fresh()->channel);
        $this->actingAs($this->manager)->post(route('notices.cancel', $first))->assertNotFound();

        $other = $this->notify($client);
        $this->actingAs($this->manager)->post(route('notices.cancel', $other))->assertRedirect();
        $this->assertNotNull($other->fresh()->cancelled_at);

        try {
            DB::transaction(fn () => DB::table('party_notices')->where('id', $first->id)->update(['body' => json_encode(['plain' => 'x'])]));
            $this->fail('A notice sent never changes.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('never changes', $e->getMessage());
        }
    }

    public function test_a_supplier_notice_is_shown_only_to_who_may_see_suppliers_and_sales_see_their_own_clients(): void
    {
        $sales = User::factory()->create(['locale' => 'en'])->assignRole(Roles::SALES);
        $own = Party::factory()->client()->create(['account_manager_id' => $sales->id, 'name' => 'Own client']);
        $others = Party::factory()->client()->create(['name' => 'Someone else']);
        $factory = Party::factory()->supplier()->create(['name' => 'Hidden factory']);
        $this->notify($own);
        $this->notify($others);
        $hidden = $this->notify($factory);

        $this->actingAs($sales)->get(route('notices.index'))->assertOk()
            ->assertSee('Own client')->assertDontSee('Someone else')->assertDontSee('Hidden factory');
        $this->actingAs($sales)->post(route('notices.sent', $hidden), ['channel' => 'email'])->assertNotFound();
    }
}
