<?php

namespace Tests\Feature\Deployments;

use App\Mail\DisposalRunReceivingMail;
use App\Models\Actionlog;
use App\Models\Asset;
use App\Models\Company;
use App\Models\DisposalRun;
use App\Models\EmailTemplate;
use App\Models\Location;
use App\Models\Statuslabel;
use App\Models\User;
use App\Services\EmailLogLinker;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Recycling and donation pickups: one run takes both, and each device that
 * leaves lands on its own final status with the day it left.
 */
class DisposalRunTest extends TestCase
{
    private User $admin;

    /** @var array<string, Statuslabel> */
    private array $status = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['leasing.pickup_receiving_to' => '', 'leasing.pickup_request_cc' => '']);
        $this->admin = User::factory()->superuser()->create(['email' => 'admin@example.test']);
        foreach (['Processing Recycling', 'Processing Donation', 'Processing Return'] as $name) {
            $this->status[$name] = Statuslabel::factory()->create(['name' => $name, 'pending' => 1, 'deployable' => 0, 'archived' => 0]);
        }
        foreach (['Recycled', 'Donated'] as $name) {
            $this->status[$name] = Statuslabel::factory()->create(['name' => $name, 'pending' => 0, 'deployable' => 0, 'archived' => 1]);
        }
    }

    private function device(string $tag, string $status, bool $checkedOut = false): Asset
    {
        $asset = Asset::factory()->create(['asset_tag' => $tag, 'status_id' => $this->status[$status]->id]);
        Asset::whereKey($asset->id)->update([
            'assigned_to' => $checkedOut ? $this->admin->id : null,
            'assigned_type' => $checkedOut ? User::class : null,
            'decommission_date' => null,
        ]);

        return $asset->fresh();
    }

    private function start(Asset ...$assets): DisposalRun
    {
        $this->actingAs($this->admin, 'web')
            ->post(route('disposal-runs.store'), ['asset_ids' => array_column($assets, 'id')])
            ->assertSessionHas('success');

        return DisposalRun::latest('id')->firstOrFail();
    }

    private function pickUp(DisposalRun $run, ?string $date = null, ?User $user = null)
    {
        return $this->actingAs($user ?? $this->admin, 'web')
            ->post(route('disposal-runs.picked-up', $run), ['picked_up_at' => $date ?? now()->toDateString()]);
    }

    public function test_the_page_lists_recycling_and_donations_together()
    {
        $this->device('RECYCLE-1', 'Processing Recycling');
        $this->device('DONATE-1', 'Processing Donation');
        $this->device('RETURN-1', 'Processing Return');
        $this->device('HELD-1', 'Processing Recycling', checkedOut: true);

        $this->actingAs($this->admin, 'web')->get('/deployments/decommissioning/pickup')
            ->assertOk()
            ->assertSee('RECYCLE-1')
            ->assertSee('DONATE-1')
            ->assertSee('HELD-1')
            ->assertSee(trans('admin/deployments/general.disposal_checked_out'))
            ->assertDontSee('RETURN-1');
        $this->get(route('deployments.decommissioning.flow', 'recycling'))
            ->assertOk()->assertSee(route('disposal-runs.index'), false);
    }

    public function test_one_run_takes_both_kinds_to_their_own_final_status()
    {
        $recycle = $this->device('RECYCLE-1', 'Processing Recycling');
        $donate = $this->device('DONATE-1', 'Processing Donation');
        $run = $this->start($recycle, $donate);
        $this->get(route('disposal-runs.show', $run))->assertOk()->assertSee('RECYCLE-1')->assertSee('DONATE-1');

        $date = now()->subDay()->toDateString();
        $this->pickUp($run, $date)->assertSessionHas('success');

        foreach ([[$recycle, 'Recycled'], [$donate, 'Donated']] as [$asset, $final]) {
            $asset->refresh();
            $this->assertEquals($this->status[$final]->id, $asset->status_id);
            $this->assertSame($date, substr((string) $asset->decommission_date, 0, 10));
            $this->assertTrue(Actionlog::where('item_type', Asset::class)->where('item_id', $asset->id)
                ->where('created_by', $this->admin->id)->where('note', 'Left on pickup run '.$run->id.'.')->exists());
        }
        $run->refresh();
        $this->assertSame('picked_up', $run->status);
        $this->assertEquals($this->admin->id, $run->picked_up_by);
        $this->assertEquals(2, $run->assets()->wherePivot('picked_up', true)->count());
        $this->get(route('disposal-runs.show', $run))->assertOk();
    }

    public function test_devices_that_cannot_go_are_skipped_with_the_reason()
    {
        $ready = $this->device('READY-1', 'Processing Recycling');
        $held = $this->device('HELD-1', 'Processing Recycling', checkedOut: true);
        $return = $this->device('RETURN-1', 'Processing Return');
        $run = $this->start($ready, $held, $return);

        $this->assertSame([$ready->id], $run->assets()->pluck('assets.id')->all());
        $this->assertStringContainsString('HELD-1: still checked out', session('warning'));
        $this->assertStringContainsString('RETURN-1: not waiting', session('warning'));

        // Already on a run, so it makes no second one.
        $this->post(route('disposal-runs.store'), ['asset_ids' => [$ready->id]])->assertSessionHas('error');
        $this->assertSame(1, DisposalRun::count());
    }

    public function test_what_did_not_leave_is_left_alone()
    {
        $went = $this->device('WENT-1', 'Processing Recycling');
        $byHand = $this->device('HAND-1', 'Processing Recycling');
        $pulled = $this->device('PULLED-1', 'Processing Recycling');
        $held = $this->device('HELD-1', 'Processing Donation');
        $run = $this->start($went, $byHand, $pulled, $held);
        Asset::whereKey($byHand->id)->update(['status_id' => $this->status['Recycled']->id]);
        Asset::whereKey($pulled->id)->update(['status_id' => $this->status['Processing Return']->id]);
        Asset::whereKey($held->id)->update(['assigned_to' => $this->admin->id, 'assigned_type' => User::class]);

        $this->pickUp($run)->assertSessionHas('success');

        $this->assertNotNull($went->fresh()->decommission_date);
        $this->assertNotNull($byHand->fresh()->decommission_date);
        $this->assertNull($pulled->fresh()->decommission_date);
        $this->assertNull($held->fresh()->decommission_date);
        $this->assertEquals($this->status['Processing Donation']->id, $held->fresh()->status_id);
        $this->assertEqualsCanonicalizing([$pulled->id, $held->id],
            $run->assets()->wherePivot('picked_up', false)->pluck('assets.id')->all());
        $this->assertStringContainsString('HELD-1', session('warning'));
    }

    public function test_nothing_changes_when_the_pickup_cannot_be_recorded()
    {
        $recycle = $this->device('RECYCLE-1', 'Processing Recycling');
        $donate = $this->device('ZDONATE-1', 'Processing Donation');
        $run = $this->start($recycle, $donate);

        $this->pickUp($run, now()->addDay()->toDateString())->assertSessionHasErrors('picked_up_at');
        $this->status['Donated']->update(['name' => 'Something else']);
        $this->pickUp($run)->assertSessionHas('error');

        $this->assertNull($recycle->fresh()->decommission_date);
        $this->assertEquals($this->status['Processing Recycling']->id, $recycle->fresh()->status_id);
        $this->assertTrue($run->fresh()->isOpen());

        // Everything on it has since been checked out, so the run stays open.
        Asset::whereIn('id', [$recycle->id, $donate->id])->update(['assigned_to' => $this->admin->id, 'assigned_type' => User::class]);
        $this->pickUp($run)->assertSessionHas('error');
        $this->assertTrue($run->fresh()->isOpen());
    }

    public function test_a_run_can_be_changed_until_it_closes()
    {
        $first = $this->device('FIRST-1', 'Processing Recycling');
        $second = $this->device('SECOND-1', 'Processing Donation');
        $run = $this->start($first);

        $this->post(route('disposal-runs.add', $run), ['asset_ids' => [$second->id]])->assertSessionHas('success');
        $this->delete(route('disposal-runs.remove', [$run, $first->id]))->assertSessionHas('success');
        $this->assertSame([$second->id], $run->assets()->pluck('assets.id')->all());

        $this->patch(route('disposal-runs.update', $run), ['collector' => 'A recycler', 'scheduled_date' => '2027-01-15']);
        $this->assertSame('scheduled', $run->fresh()->status);
        $this->patch(route('disposal-runs.update', $run), ['scheduled_date' => null]);
        $this->assertSame('open', $run->fresh()->status);
        $this->assertSame('A recycler', $run->fresh()->collector);

        $this->post(route('disposal-runs.cancel', $run))->assertSessionHas('success');
        $this->pickUp($run)->assertSessionHas('error');
        $this->assertNull($second->fresh()->decommission_date);

        // Cancelled, so its device can go on the next run.
        $this->assertNotSame($run->id, $this->start($second)->id);
    }

    public function test_the_csv_is_safe_to_open_in_a_spreadsheet()
    {
        $asset = $this->device('CSV-1', 'Processing Recycling');
        Asset::whereKey($asset->id)->update(['name' => '=1+1']);
        $run = $this->start($asset);

        $csv = $this->get(route('disposal-runs.csv', $run))->assertOk()->streamedContent();

        $this->assertStringContainsString('CSV-1', $csv);
        $this->assertStringContainsString("'=1+1", $csv);
    }

    public function test_the_api_covers_a_whole_run()
    {
        $first = $this->device('FIRST-1', 'Processing Recycling');
        $second = $this->device('SECOND-1', 'Processing Donation');
        $held = $this->device('HELD-1', 'Processing Recycling', checkedOut: true);
        $this->actingAsForApi($this->admin);

        $this->getJson(route('api.disposal-runs.index'))->assertOk()->assertJsonPath('payload.waiting_total', 3);
        $this->postJson(route('api.disposal-runs.store'), ['asset_ids' => [$held->id]])->assertJsonPath('status', 'error');
        $id = $this->postJson(route('api.disposal-runs.store'), ['asset_ids' => [$first->id, $held->id]])
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('payload.skipped.HELD-1', trans('admin/deployments/general.disposal_skip_checked_out'))
            ->json('payload.run.id');
        $this->postJson(route('api.disposal-runs.add', $id), ['asset_ids' => [$second->id]])->assertJsonPath('payload.added', 1);
        $this->deleteJson(route('api.disposal-runs.remove', [$id, $first->id]))->assertJsonPath('payload.run.assets.0.id', $second->id);
        $this->patchJson(route('api.disposal-runs.update', $id), ['scheduled_date' => '2027-01-15'])->assertJsonPath('payload.run.status', 'scheduled');
        $this->postJson(route('api.disposal-runs.picked-up', $id), ['picked_up_at' => now()->toDateString()])
            ->assertJsonPath('payload.picked_up', 1)
            ->assertJsonPath('payload.run.status', 'picked_up')
            ->assertJsonPath('payload.run.assets.0.status', 'Donated');
        $this->postJson(route('api.disposal-runs.cancel', $id))->assertJsonPath('status', 'error');
        $this->getJson(route('api.disposal-runs.show', $id))->assertJsonPath('payload.assets.0.picked_up', true);
    }

    public function test_readers_can_look_but_not_change()
    {
        $asset = $this->device('RECYCLE-1', 'Processing Recycling');
        $run = $this->start($asset);
        $reader = User::factory()->create(['permissions' => json_encode(['deployments.view' => '1'])]);

        $this->actingAs($reader, 'web')->get(route('disposal-runs.index'))->assertOk();
        $this->get(route('disposal-runs.show', $run))->assertOk()
            ->assertDontSee(route('disposal-runs.picked-up', $run), false);
        $this->post(route('disposal-runs.store'), ['asset_ids' => [$asset->id]])->assertForbidden();
        $this->post(route('disposal-runs.picked-up', $run), ['picked_up_at' => now()->toDateString()])->assertForbidden();
        $this->post(route('disposal-runs.cancel', $run))->assertForbidden();
        $this->actingAsForApi($reader)->getJson(route('api.disposal-runs.index'))->assertOk();
        $this->postJson(route('api.disposal-runs.picked-up', $run), [])->assertForbidden();
        $this->actingAsForApi(User::factory()->create())->getJson(route('api.disposal-runs.index'))->assertForbidden();
    }

    private function companyUser(Company $company): User
    {
        return User::factory()->create([
            'company_id' => $company->id,
            'permissions' => json_encode(['deployments.view' => '1', 'deployments.edit' => '1']),
        ]);
    }

    public function test_a_run_holding_another_companys_device_is_out_of_reach()
    {
        [$ours, $theirs] = Company::factory()->count(2)->create();
        $mine = $this->device('OURS-1', 'Processing Recycling');
        $other = $this->device('THEIRS-1', 'Processing Recycling');
        Asset::whereKey($mine->id)->update(['company_id' => $ours->id]);
        Asset::whereKey($other->id)->update(['company_id' => $theirs->id]);
        $spare = $this->device('OURS-2', 'Processing Recycling');
        Asset::whereKey($spare->id)->update(['company_id' => $ours->id]);
        $mixed = $this->start($mine, $other);
        $deleted = $this->device('THEIRS-2', 'Processing Recycling');
        Asset::whereKey($deleted->id)->update(['company_id' => $theirs->id]);
        $trashed = $this->start($deleted);
        $deleted->delete();
        $this->settings->enableMultipleFullCompanySupport();
        $user = $this->companyUser($ours);
        $date = ['picked_up_at' => now()->toDateString()];

        foreach ([$mixed, $trashed] as $run) {
            $this->actingAs($user, 'web');
            $this->get(route('disposal-runs.show', $run))->assertRedirect(route('disposal-runs.index'));
            $this->get(route('disposal-runs.csv', $run))->assertRedirect(route('disposal-runs.index'));
            $this->post(route('disposal-runs.add', $run), ['asset_ids' => [$spare->id]])->assertRedirect(route('disposal-runs.index'));
            $this->delete(route('disposal-runs.remove', [$run, $mine->id]))->assertRedirect(route('disposal-runs.index'));
            $this->patch(route('disposal-runs.update', $run), ['notes' => 'x'])->assertRedirect(route('disposal-runs.index'));
            $this->post(route('disposal-runs.picked-up', $run), $date)->assertRedirect(route('disposal-runs.index'));
            $this->post(route('disposal-runs.cancel', $run))->assertRedirect(route('disposal-runs.index'));

            $this->actingAsForApi($user);
            foreach ([
                $this->getJson(route('api.disposal-runs.show', $run)),
                $this->postJson(route('api.disposal-runs.add', $run), ['asset_ids' => [$spare->id]]),
                $this->deleteJson(route('api.disposal-runs.remove', [$run, $mine->id])),
                $this->patchJson(route('api.disposal-runs.update', $run), ['notes' => 'x']),
                $this->postJson(route('api.disposal-runs.picked-up', $run), $date),
                $this->postJson(route('api.disposal-runs.cancel', $run)),
            ] as $response) {
                $this->assertNotSame('success', $response->json('status'));
                $response->assertDontSee('THEIRS-');
            }
        }

        $this->getJson(route('api.disposal-runs.index'))->assertOk()
            ->assertJsonPath('payload.runs', [])->assertDontSee('THEIRS-');
        $this->actingAs($user, 'web')->get(route('disposal-runs.index'))->assertOk()->assertDontSee('THEIRS-');

        $this->actingAs($this->admin, 'web');
        $this->assertTrue($mixed->fresh()->isOpen());
        $this->assertNull($mixed->fresh()->notes);
        $this->assertEqualsCanonicalizing([$mine->id, $other->id], $mixed->assets()->pluck('assets.id')->all());
        $this->assertNull($mine->fresh()->decommission_date);
        $this->get(route('disposal-runs.show', $mixed))->assertOk();
    }

    public function test_a_company_works_its_own_runs_and_an_empty_one_stays_with_its_creator()
    {
        [$ours, $theirs] = Company::factory()->count(2)->create();
        $mine = $this->device('OURS-1', 'Processing Recycling');
        $other = $this->device('THEIRS-1', 'Processing Recycling');
        Asset::whereKey($mine->id)->update(['company_id' => $ours->id]);
        Asset::whereKey($other->id)->update(['company_id' => $theirs->id]);
        $this->settings->enableMultipleFullCompanySupport();
        $creator = $this->companyUser($ours);

        // Another company's device is not added.
        $this->actingAs($creator, 'web')
            ->post(route('disposal-runs.store'), ['asset_ids' => [$mine->id, $other->id]])
            ->assertSessionHas('success');
        $run = DisposalRun::firstOrFail();
        $this->assertSame([$mine->id], $run->assets()->pluck('assets.id')->all());

        $this->actingAs($this->companyUser($ours), 'web')->get(route('disposal-runs.show', $run))->assertOk();
        $this->actingAs($this->companyUser($theirs), 'web')->get(route('disposal-runs.show', $run))->assertRedirect(route('disposal-runs.index'));

        $this->actingAs($creator, 'web')->delete(route('disposal-runs.remove', [$run, $mine->id]))->assertSessionHas('success');
        $this->get(route('disposal-runs.show', $run))->assertOk();
        $this->actingAs($this->companyUser($theirs), 'web')->get(route('disposal-runs.show', $run))->assertRedirect(route('disposal-runs.index'));
        $this->post(route('disposal-runs.add', $run), ['asset_ids' => [$other->id]])->assertRedirect(route('disposal-runs.index'));

        $this->actingAs($creator, 'web')->post(route('disposal-runs.add', $run), ['asset_ids' => [$mine->id]]);
        $this->pickUp($run, user: $creator)->assertSessionHas('success');
        $this->assertNotNull($mine->fresh()->decommission_date);
    }

    public function test_a_run_that_does_not_exist_leads_back_to_the_list()
    {
        $this->actingAs($this->admin, 'web')->get(route('disposal-runs.show', 999999))
            ->assertRedirect(route('disposal-runs.index'))
            ->assertSessionHas('error');
    }

    public function test_receiving_is_told_once_and_again_when_the_booking_changes()
    {
        Mail::fake();
        config(['leasing.pickup_receiving_to' => 'dock@example.test', 'leasing.pickup_request_cc' => 'team@example.test']);
        $asset = $this->device('RECYCLE-1', 'Processing Recycling');
        $run = $this->start($asset);

        $this->patch(route('disposal-runs.update', $run), ['collector' => 'A recycler']);
        Mail::assertNothingSent();

        $booking = ['collector' => 'A recycler', 'reference' => 'R-7', 'scheduled_date' => '2027-03-10', 'scheduled_window' => '10:00-12:00'];
        $this->patch(route('disposal-runs.update', $run), $booking)->assertSessionHas('success');
        Mail::assertSent(DisposalRunReceivingMail::class, fn (DisposalRunReceivingMail $mail) => $mail->hasTo('dock@example.test')
            && $mail->hasCc('team@example.test')
            && $mail->hasCc('admin@example.test')
            && ! $mail->updated);
        $this->assertNotNull($run->fresh()->receiving_notified_at);

        $notice = new DisposalRunReceivingMail($run->fresh(), $this->admin);
        foreach (['A recycler', 'R-7', 'Wednesday, March 10, 2027', '10:00-12:00', $asset->model->name] as $text) {
            $notice->assertSeeInHtml($text);
        }
        $notice->assertDontSeeInHtml('RECYCLE-1');

        // Saved again unchanged, or with only new notes: nothing to tell them.
        $this->patch(route('disposal-runs.update', $run), $booking + ['notes' => 'Bring a cart']);
        Mail::assertSent(DisposalRunReceivingMail::class, 1);

        $this->patch(route('disposal-runs.update', $run), ['scheduled_window' => '13:00-15:00']);
        Mail::assertSent(DisposalRunReceivingMail::class, 2);
        Mail::assertSent(DisposalRunReceivingMail::class, fn (DisposalRunReceivingMail $mail) => $mail->updated);
    }

    public function test_receiving_is_not_told_when_it_should_not_be()
    {
        Mail::fake();
        $run = $this->start($this->device('RECYCLE-1', 'Processing Recycling'));
        $update = fn (array $data) => $this->patch(route('disposal-runs.update', $run), $data)->assertSessionHas('success');

        // No address is set, staff chose not to, or it would leave the organization.
        $update(['scheduled_date' => '2027-03-10']);
        config(['leasing.pickup_receiving_to' => 'dock@example.test']);
        $update(['scheduled_window' => '10:00', 'notify_receiving' => '0']);
        config(['leasing.pickup_receiving_to' => 'dock@outside.example']);
        $update(['scheduled_window' => '11:00']);

        Mail::assertNothingSent();
        $this->assertNull($run->fresh()->receiving_notified_at);
    }

    public function test_a_failed_email_keeps_the_booking_and_saving_again_retries()
    {
        config(['leasing.pickup_receiving_to' => 'dock@example.test']);
        $run = $this->start($this->device('RECYCLE-1', 'Processing Recycling'));
        $mailer = Mail::getFacadeRoot();
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('relay down'));

        $this->patch(route('disposal-runs.update', $run), ['scheduled_date' => '2027-03-10'])->assertSessionHas('success');
        $this->assertSame('scheduled', $run->fresh()->status);
        $this->assertNull($run->fresh()->receiving_notified_at);

        Mail::swap($mailer);
        Mail::fake();
        $this->patch(route('disposal-runs.update', $run), ['scheduled_date' => '2027-03-10']);
        Mail::assertSent(DisposalRunReceivingMail::class, 1);
    }

    public function test_the_api_tells_receiving_when_a_run_starts_with_a_date()
    {
        Mail::fake();
        config(['leasing.pickup_receiving_to' => 'dock@example.test']);
        $first = $this->device('FIRST-1', 'Processing Recycling');
        $second = $this->device('SECOND-1', 'Processing Donation');
        $this->actingAsForApi($this->admin);

        $this->postJson(route('api.disposal-runs.store'), [
            'asset_ids' => [$first->id], 'scheduled_date' => '2027-03-10', 'notify_receiving' => false,
        ])->assertJsonPath('payload.run.receiving_notified_at', null);
        Mail::assertNothingSent();

        $sent = $this->postJson(route('api.disposal-runs.store'), ['asset_ids' => [$second->id], 'scheduled_date' => '2027-03-10'])
            ->json('payload.run.receiving_notified_at');
        $this->assertNotNull($sent);
        Mail::assertSent(DisposalRunReceivingMail::class, 1);
    }

    public function test_typed_text_stays_text_in_the_receiving_email()
    {
        $link = '[Open](https://evil.example/x)';
        $image = '![x](https://evil.example/pixel.png)';
        $asset = $this->device('RECYCLE-1', 'Processing Recycling');
        $asset->model->update(['name' => 'Model | '.$link]);
        Asset::whereKey($asset->id)->update(['location_id' => Location::factory()->create(['name' => 'Room '.$link])->id]);
        $sender = User::factory()->superuser()->create(['first_name' => $link, 'last_name' => 'Sender']);
        $run = $this->start($asset);
        $run->update([
            'collector' => $link.' <b>bold</b> <https://evil.example/y>',
            'reference' => $image."\n\n# Heading\n\n[ref]: https://evil.example/z",
            'scheduled_window' => '\\[Open](https://evil.example/w) `code`',
            'scheduled_date' => '2027-03-10',
        ]);

        $check = function () use ($run, $sender) {
            $html = (new DisposalRunReceivingMail($run->fresh(), $sender))->render();
            $this->assertDoesNotMatchRegularExpression('/(href|src)="[^"]*evil\.example/i', $html);
            $this->assertStringNotContainsString('<b>bold</b>', $html);
            $this->assertStringContainsString('[Open](https://evil.example/x)', $html);

            return $html;
        };

        $html = $check();
        $this->assertStringContainsString('Model | [Open]', $html);
        $this->assertStringContainsString('&lt;b&gt;bold', $html);
        $this->assertStringNotContainsString('>Heading</h1>', $html);

        // Custom wording gets the same plain values.
        EmailTemplate::updateOrCreate(['key' => DisposalRunReceivingMail::KEY], [
            'body' => 'CUSTOM {{run.collector}} {{run.reference}} {{when}} {{sender.full_name}} {{#each locations}}{{@key}} {{/each}}{{#each models}}{{@key}} {{/each}}',
        ]);
        $this->assertStringContainsString('CUSTOM', $check());
    }

    public function test_single_line_details_reject_line_breaks()
    {
        $run = $this->start($this->device('RECYCLE-1', 'Processing Recycling'));

        foreach (['collector', 'reference', 'scheduled_window'] as $field) {
            $this->patch(route('disposal-runs.update', $run), [$field => "one\ntwo"])->assertSessionHasErrors($field);
        }
        $this->patch(route('disposal-runs.update', $run), ['notes' => "one\ntwo"])->assertSessionHasNoErrors();
    }

    public function test_the_email_log_links_the_notice_to_its_run_and_devices()
    {
        $asset = $this->device('RECYCLE-1', 'Processing Recycling');
        $run = $this->start($asset);

        $linked = collect(EmailLogLinker::fromData((new DisposalRunReceivingMail($run, $this->admin))->buildViewData()));

        $this->assertTrue($linked->contains(fn ($model) => $model instanceof DisposalRun && $model->is($run)));
        $this->assertTrue($linked->contains(fn ($model) => $model instanceof Asset && $model->id === $asset->id));
    }

    public function test_a_pickup_recorded_by_mistake_can_be_undone()
    {
        $recycle = $this->device('RECYCLE-1', 'Processing Recycling');
        $donate = $this->device('DONATE-1', 'Processing Donation');
        $run = $this->start($recycle, $donate);
        $this->pickUp($run)->assertSessionHas('success');
        $this->get(route('disposal-runs.show', $run))->assertSee('Undo pickup');

        $this->post(route('disposal-runs.undo-picked-up', $run))->assertSessionHas('success');

        foreach ([[$recycle, 'Processing Recycling'], [$donate, 'Processing Donation']] as [$asset, $status]) {
            $asset->refresh();
            $this->assertEquals($this->status[$status]->id, $asset->status_id);
            $this->assertNull($asset->decommission_date);
        }
        $run->refresh();
        $this->assertSame('open', $run->status);
        $this->assertNull($run->picked_up_at);

        // Open again, so it can be picked up for real.
        $this->pickUp($run)->assertSessionHas('success');
        $this->assertSame('picked_up', $run->fresh()->status);
    }

    public function test_undoing_a_pickup_leaves_a_device_changed_since_alone()
    {
        $recycle = $this->device('RECYCLE-1', 'Processing Recycling');
        $other = $this->device('RECYCLE-2', 'Processing Recycling');
        $run = $this->start($recycle, $other);
        $this->pickUp($run, now()->subDays(2)->toDateString());
        Asset::whereKey($other->id)->update(['decommission_date' => now()->toDateString()]);

        $this->post(route('disposal-runs.undo-picked-up', $run))->assertSessionHas('warning');

        $this->assertNull($recycle->fresh()->decommission_date);
        $this->assertEquals($this->status['Recycled']->id, $other->fresh()->status_id);
    }

    public function test_a_cancelled_run_can_be_reopened_over_the_api()
    {
        $recycle = $this->device('RECYCLE-1', 'Processing Recycling');
        $run = $this->start($recycle);
        $this->actingAsForApi($this->admin)->postJson(route('api.disposal-runs.cancel', $run))->assertOk();

        $this->actingAsForApi($this->admin)->postJson(route('api.disposal-runs.reopen', $run))
            ->assertOk()->assertJsonPath('status', 'success');
        $this->assertSame('open', $run->fresh()->status);

        $this->actingAsForApi($this->admin)->postJson(route('api.disposal-runs.picked-up', $run), ['picked_up_at' => now()->toDateString()])->assertOk();
        $this->actingAsForApi($this->admin)->postJson(route('api.disposal-runs.undo-picked-up', $run))
            ->assertOk()->assertJsonPath('status', 'success');
        $this->assertEquals($this->status['Processing Recycling']->id, $recycle->fresh()->status_id);
    }

    public function test_a_cancelled_run_stays_closed_if_its_device_went_on_another_run()
    {
        $recycle = $this->device('RECYCLE-1', 'Processing Recycling');
        $run = $this->start($recycle);
        $this->post(route('disposal-runs.cancel', $run));
        $this->start($recycle);

        $this->post(route('disposal-runs.reopen', $run))->assertSessionHas('error');
        $this->assertSame('cancelled', $run->fresh()->status);
    }

    public function test_every_change_on_a_run_asks_first()
    {
        $recycle = $this->device('RECYCLE-1', 'Processing Recycling');
        $this->actingAs($this->admin, 'web')->get(route('disposal-runs.index'))->assertSee('Start a pickup run with :count device(s)?', false);
        $run = $this->start($recycle);

        $this->get(route('disposal-runs.show', $run))->assertSee('Remove RECYCLE-1 from this run?');
    }
}
