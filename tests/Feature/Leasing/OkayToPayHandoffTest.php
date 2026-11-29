<?php

namespace Tests\Feature\Leasing;

use App\Models\Asset;
use App\Models\OkayToPayDelivery;
use App\Models\Order;
use App\Models\OrderInvoice;
use App\Models\OrderItem;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\User;
use App\Services\InvoiceApproval;
use App\Services\Leasing\OkayToPay;
use App\Services\Leasing\OkayToPayAcceptance;
use App\Services\Leasing\OkayToPayFlow;
use App\Services\Leasing\OkayToPayFlowEvidence;
use App\Services\Leasing\OkayToPayHistory;
use App\Services\Teams\TeamsCard;
use App\Services\Teams\TeamsNotifier;
use Closure;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;
use Tests\TestCase;

/**
 * What happens between claiming an OK to pay and knowing it was sent, with
 * real connections and processes. Other connections cannot see what a test's
 * own transaction has not committed, so these commit, and put every table
 * back as it was afterwards.
 */
class OkayToPayHandoffTest extends TestCase
{
    private const MIGRATION = '2026_11_28_130000_create_okay_to_pay_flows';

    /** @var array<string, Collection<int, \stdClass>>|null */
    private ?array $tables = null;

    /** @var array<int, string> */
    private array $cards = [];

    private string $dir;

    private ?Supplier $vendor = null;

    private ?PurchaseOrder $po = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('These need MySQL row locks.');
        }

        $this->dir = sys_get_temp_dir().'/okp-'.bin2hex(random_bytes(6));
        mkdir($this->dir);

        config([
            'leasing.okp_mode' => 'auto',
            'leasing.okp_review_hours' => 0,
            'leasing.okp_invoices_from' => '2026-09-01',
            'leasing.okp_to' => 'lessor@lessor.test',
            'leasing.okp_cc' => 'rep@lessor.test',
            'leasing.okp_from_address' => 'lease-approver@example.test',
            'leasing.okp_lessor' => 'Lessor One',
            'leasing.purchase_okp_mode' => 'auto',
            'leasing.purchase_okp_review_hours' => 0,
            'leasing.purchase_okp_invoices_from' => '2026-09-01',
            'leasing.purchase_okp_to' => 'payables@example.test',
            'leasing.purchase_okp_cc' => 'team@example.test',
            'leasing.purchase_okp_from_address' => 'buyer@example.test',
            'leasing.internal_domains' => 'example.test',
        ]);
        $lessor = Supplier::factory()->create(['name' => 'Lessor One', 'email' => 'lessor@lessor.test']);
        Asset::factory()->create(['lease_contract_id' => '700100-001', 'lessor_id' => $lessor->id]);

        $teams = \Mockery::mock(TeamsNotifier::class)->shouldIgnoreMissing();
        $teams->shouldReceive('send')->andReturnUsing(function (TeamsCard $card) {
            $this->cards[] = json_encode($card->cards());

            return true;
        });
        $this->app->instance(TeamsNotifier::class, $teams);
        $this->mailer();
    }

    protected function tearDown(): void
    {
        try {
            OkayToPayDelivery::flushEventListeners();
            if ($this->tables !== null) {
                DB::purge('okp_second');
                $this->restoreTables();
            }
            if (isset($this->dir)) {
                array_map(unlink(...), glob($this->dir.'/*'));
                rmdir($this->dir);
            }
        } finally {
            parent::tearDown();
        }
    }

    /** @return array<int, string|null> */
    protected function connectionsToTransact()
    {
        return config('database.connections.'.config('database.default').'.driver') === 'mysql' ? [] : parent::connectionsToTransact();
    }

    /** Before the first thing that is not rolled back, and again before the last. */
    protected function beforeRefreshingDatabase()
    {
        if (config('database.connections.'.config('database.default').'.driver') === 'mysql') {
            self::refuseUnlessForTests($this->app->environment(), DB::connection()->getDatabaseName());
        }
    }

    /** By name, because "testing" is only what this process says about itself. */
    private static function refuseUnlessForTests(string $environment, string $database): void
    {
        if ($environment !== 'testing' || ! preg_match('/_test(_\d+)?\z/', $database)) {
            throw new \RuntimeException("Refusing to empty and refill \"$database\" ($environment). "
                .'Its name must end in _test, or _test_ and a number, as in a parallel run.');
        }
    }

    protected function afterRefreshingDatabase()
    {
        if (DB::getDriverName() === 'mysql') {
            // Nothing is wrapped, so commits are real: use what production does.
            $this->app->instance('db.transactions', new DatabaseTransactionsManager);
            DB::connection()->setTransactionManager($this->app->make('db.transactions'));

            $this->tables = [];
            foreach (Schema::getTableListing(DB::getDatabaseName(), schemaQualified: false) as $table) {
                $this->tables[$table] = DB::table($table)->get();
            }
        }
    }

    private function restoreTables(): void
    {
        // What the server says it is, not what is configured.
        self::refuseUnlessForTests($this->app->environment(), (string) DB::scalar('select database()'));

        Schema::withoutForeignKeyConstraints(function () {
            foreach ($this->tables as $table => $rows) {
                DB::table($table)->delete();
                foreach ($rows->chunk(200) as $chunk) {
                    DB::table($table)->insert($chunk->map(fn ($row) => (array) $row)->values()->all());
                }
            }
        });
    }

    /** Every email is written to a file, so other processes' count too. */
    private function mailer(?Closure $during = null): void
    {
        $file = $this->dir.'/mail';
        Mail::swap(new MailManager($this->app));
        Mail::mailer()->setSymfonyTransport(new class($file, $during) implements TransportInterface
        {
            public function __construct(private string $file, private ?Closure $during) {}

            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                // Once, because what it does may send too.
                [$during, $this->during] = [$this->during, null];
                if ($during) {
                    $during();
                }
                $envelope ??= Envelope::create($message);
                file_put_contents($this->file, implode(',', array_map(fn ($to) => $to->getAddress(), $envelope->getRecipients()))."\n", FILE_APPEND | LOCK_EX);

                return new SentMessage($message, $envelope);
            }

            public function __toString(): string
            {
                return 'test';
            }
        });
    }

    /** @return array<int, string> the recipients of each email */
    private function mails(): array
    {
        return is_file($this->dir.'/mail') ? file($this->dir.'/mail', FILE_IGNORE_NEW_LINES) : [];
    }

    /** A purchase or lease that is held only for acceptance. All share a vendor, and purchases a PO. */
    private function invoice(string $number, bool $lease = false, ?Order $order = null): OrderInvoice
    {
        $this->vendor ??= Supplier::factory()->create();
        $this->po ??= PurchaseOrder::factory()->create(['po_number' => 'PO-TEST-1', 'supplier_id' => $this->vendor->id]);
        $order ??= Order::factory()->create([
            'order_number' => 'ORD-'.uniqid(), 'status' => 'ordered', 'supplier_id' => $this->vendor->id,
            'quote_total' => 10000, 'quote_confirmed_at' => now(), 'purchase_order_id' => $this->po->id,
            'funding_account' => $lease ? 'lease_admin' : 'purchase_admin', 'lease_schedule' => $lease ? '700100-009' : null,
        ]);
        $invoice = OrderInvoice::factory()->create([
            'order_id' => $order->id, 'invoice_number' => $number, 'invoice_date' => '2026-09-10', 'invoice_type' => 'standard',
            'subtotal' => 100, 'tax_gst' => 5, 'tax_pst' => 0, 'shipping' => 0, 'total' => 105, 'approval_status' => 'pending',
        ]);
        OrderItem::factory()->create([
            'order_id' => $order->id, 'invoice_id' => $invoice->id, 'description' => 'Test laptop', 'quantity' => 1,
            'unit_cost' => 100, 'warranty_cost' => 0, 'item_type' => Asset::class, 'item_id' => Asset::factory()->create()->id,
        ]);
        app(OkayToPay::class)->consider($invoice->refresh());
        $this->assertSame(OkayToPay::HELD, $invoice->refresh()->okp_status);

        return $invoice;
    }

    private function accept(OrderInvoice $invoice): OrderInvoice
    {
        $evidence = app(OkayToPayAcceptance::class);
        $evidence->record($invoice, User::factory()->superuser()->create(), [
            'decision' => 'accept',
            'fingerprint' => $evidence->fingerprint($invoice),
            'expected_acceptance_id' => $evidence->latest($invoice)?->id,
            'received_in_full' => true,
            'satisfactory' => true,
            'receipt_reference' => 'Receiving record TEST-RECEIPT',
            'acceptance_reference' => 'Inspection record TEST-CHECK',
        ]);

        return $invoice->refresh();
    }

    private function ready(string $number, bool $lease = false, ?Order $order = null): OrderInvoice
    {
        $invoice = $this->accept($this->invoice($number, $lease, $order));
        $this->assertSame(OkayToPay::QUEUED, $invoice->okp_status, json_encode($invoice->okp_reasons));

        return $invoice;
    }

    private function approve(OrderInvoice $invoice): void
    {
        $actor = User::factory()->superuser()->create();
        $this->actingAs($actor);
        app(InvoiceApproval::class)->apply($invoice, $actor, ['approval_status' => 'approved']);
    }

    /** @return Collection<int, OrderInvoice> one ready to send, or two on one order */
    private function readyGroup(bool $grouped, bool $lease = false): Collection
    {
        config(['leasing.okp_group_by_order' => $grouped, 'leasing.purchase_okp_group_by_order' => $grouped]);
        $first = $this->ready('INV-A', $lease);
        $all = collect([$first]);
        if ($grouped) {
            $all->push($this->ready('INV-A2', $lease, $first->order));
        }
        $this->travel(1)->seconds();

        return $all;
    }

    /** @return array<string, int> */
    private function pass(): array
    {
        return app(OkayToPay::class)->dispatchDue();
    }

    /**
     * Run on another connection that gives up on a lock after two seconds.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function onSecond(Closure $work): mixed
    {
        $default = DB::getDefaultConnection();
        config(['database.connections.okp_second' => config("database.connections.$default")]);
        DB::setDefaultConnection('okp_second');
        try {
            DB::statement('set session innodb_lock_wait_timeout = 2');

            return $work();
        } finally {
            DB::setDefaultConnection($default);
        }
    }

    /**
     * Run in other processes. Null means it was killed before it finished.
     *
     * @param  array<int, Closure>  $jobs
     * @return array<int, mixed>
     */
    private function processes(array $jobs, ?Closure $meanwhile = null): array
    {
        if (! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
            $this->markTestSkipped('This needs other processes.');
        }

        // A connection cannot be shared with another process.
        DB::disconnect();
        $pids = [];
        foreach ($jobs as $i => $job) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                try {
                    $result = $job();
                } catch (\Throwable $e) {
                    $result = $e::class.': '.$e->getMessage();
                }
                file_put_contents("$this->dir/result-$i", json_encode($result));
                // No shutdown code, which belongs to the parent.
                posix_kill(getmypid(), SIGKILL);
            }
            $pids[] = $pid;
        }

        try {
            if ($meanwhile) {
                $meanwhile();
            }
        } finally {
            foreach ($pids as $pid) {
                pcntl_waitpid($pid, $status);
            }
        }

        return array_map(fn ($i) => is_file("$this->dir/result-$i")
            ? json_decode(file_get_contents("$this->dir/result-$i"), true) : null, array_keys($jobs));
    }

    private function signal(string $name): void
    {
        touch("$this->dir/signal-$name");
    }

    private function await(string $name): void
    {
        for ($i = 0; $i < 1000 && ! file_exists("$this->dir/signal-$name"); $i++) {
            usleep(10000);
            clearstatcache();
        }
        if (! file_exists("$this->dir/signal-$name")) {
            throw new \RuntimeException("Nothing signalled $name");
        }
    }

    /** Once, as soon as the claim, or all of a group's, is committed. */
    private function onceClaimed(Closure $do): void
    {
        $done = false;
        $once = function () use (&$done, $do) {
            if (! $done) {
                $done = true;
                $do();
            }
        };
        OkayToPayDelivery::created(fn () => DB::afterCommit($once));
    }

    /** @return array<string, array{bool, bool}> */
    public static function sends(): array
    {
        return [
            'one purchase' => [false, false],
            'grouped purchases' => [true, false],
            'one lease' => [false, true],
            'grouped leases' => [true, true],
        ];
    }

    #[DataProvider('sends')]
    public function test_nothing_else_waits_for_the_mail_server(bool $grouped, bool $lease): void
    {
        $sending = $this->readyGroup($grouped, $lease);
        $approved = $this->ready('INV-B', $lease);
        $accepted = $this->invoice('INV-C', $lease);
        $claimed = $this->ready('INV-D', $lease);
        $this->travel(1)->seconds();
        $seen = null;

        $this->mailer(function () use ($approved, $accepted, $claimed, $sending, &$seen) {
            $this->onSecond(function () use ($approved, $accepted, $claimed, $sending, &$seen) {
                // Committed, so it can already be seen from here.
                $seen = OkayToPayDelivery::whereIn('invoice_id', $sending->pluck('id'))->where('status', OkayToPay::SENDING)->count();
                foreach (['okay_to_pay_locks', 'suppliers', 'purchase_orders', 'email_templates'] as $table) {
                    DB::transaction(fn () => DB::select("select * from $table for update nowait"));
                }
                $this->approve(OrderInvoice::find($approved->id));
                $this->accept(OrderInvoice::find($accepted->id));
                $this->assertTrue(app(OkayToPay::class)->send(OrderInvoice::find($claimed->id)));
            });
        });

        $sent = $grouped ? app(OkayToPay::class)->sendTogether($sending) : (int) app(OkayToPay::class)->send($sending->first());

        $this->assertSame($sending->count(), $sent, json_encode(OkayToPayDelivery::pluck('error')));
        $this->assertSame($sending->count(), $seen);
        $this->assertSame('approved', $approved->fresh()->approval_status);
        $this->assertSame(OkayToPay::QUEUED, $accepted->fresh()->okp_status);
        $this->assertSame(OkayToPay::SENT, $claimed->fresh()->okp_status);
        $to = $lease ? 'lessor@lessor.test,rep@lessor.test' : 'payables@example.test,team@example.test';
        $this->assertSame([$to, $to], $this->mails());
    }

    /** @return array<string, array{string}> */
    public static function links(): array
    {
        return [
            'its number changed before' => ['number before'],
            'its vendor changed before' => ['vendor before'],
            'its number changed while the mail goes' => ['number during'],
            'its vendor changed while the mail goes' => ['vendor during'],
        ];
    }

    #[DataProvider('links')]
    public function test_a_linked_invoice_on_another_order_is_refused_while_the_mail_goes(string $link): void
    {
        $sending = $this->readyGroup(false)->first();
        $vendor = $this->vendor;
        if ($link === 'vendor during') {
            [$this->vendor, $this->po] = [Supplier::factory()->create(), null];
            $this->po = PurchaseOrder::factory()->create(['po_number' => 'PO-TEST-2', 'supplier_id' => $this->vendor->id]);
        }
        $rival = $this->invoice($link === 'number during' ? 'INV-OTHER' : 'INV-A');
        if ($link === 'number before') {
            $rival->update(['invoice_number' => 'INV-RENAMED']);
        } elseif ($link === 'vendor before') {
            $other = Supplier::factory()->create();
            $rival->order->update(['supplier_id' => $other->id,
                'purchase_order_id' => PurchaseOrder::factory()->create(['po_number' => 'PO-TEST-3', 'supplier_id' => $other->id])->id]);
        }
        $rival = $this->accept(OrderInvoice::find($rival->id));
        $this->assertSame(OkayToPay::QUEUED, $rival->okp_status, json_encode($rival->okp_reasons));
        $this->travel(1)->seconds();
        $refused = [];

        $this->mailer(function () use ($rival, $link, $vendor, &$refused) {
            $this->onSecond(function () use ($rival, $link, $vendor, &$refused) {
                if ($link === 'number during') {
                    OrderInvoice::find($rival->id)->update(['invoice_number' => 'INV-A']);
                } elseif ($link === 'vendor during') {
                    Order::find($rival->order_id)->update(['supplier_id' => $vendor->id]);
                }
                foreach (['approve', 'accept'] as $how) {
                    try {
                        $this->{$how}(OrderInvoice::find($rival->id));
                        $refused[$how] = 'allowed';
                    } catch (ValidationException $e) {
                        $refused[$how] = implode(' ', array_merge(...array_values($e->errors())));
                    }
                }
                $refused['claim'] = app(OkayToPay::class)->send(OrderInvoice::find($rival->id)) ? 'allowed'
                    : implode(' ', OrderInvoice::find($rival->id)->okp_reasons ?? []);
            });
        });

        $this->assertTrue(app(OkayToPay::class)->send($sending));
        foreach (['approve', 'accept', 'claim'] as $how) {
            $this->assertStringContainsString('already been reserved', $refused[$how], $how);
        }
        $this->assertSame(1, OkayToPayDelivery::count());
        $this->assertCount(1, $this->mails());
    }

    public function test_two_linked_claims_at_once_send_one_email(): void
    {
        $first = $this->ready('INV-A');
        $second = $this->invoice('INV-A');
        $second->update(['invoice_number' => 'INV-RENAMED']);
        $second = $this->accept(OrderInvoice::find($second->id));
        $this->travel(1)->seconds();
        $this->mailer(fn () => usleep(300000));

        $job = fn (int $id) => function () use ($id) {
            DB::select('select 1');
            $this->await('go');

            return app(OkayToPay::class)->send(OrderInvoice::find($id));
        };
        $results = $this->processes([$job($first->id), $job($second->id)], function () {
            usleep(200000);
            $this->signal('go');
        });

        sort($results);
        $this->assertSame([false, true], $results);
        $this->assertCount(1, $this->mails());
        $this->assertSame(1, OkayToPayDelivery::count());
    }

    /** @return array<string, array{string, bool}> */
    public static function lockTimeouts(): array
    {
        return [
            'cleared by the next try' => ['retry', false],
            'cleared by the next try, grouped' => ['retry', true],
            'cleared after the last try' => ['release', false],
            'cleared after the last try, grouped' => ['release', true],
            'never cleared' => ['never', false],
            'never cleared, grouped' => ['never', true],
        ];
    }

    #[DataProvider('lockTimeouts')]
    public function test_a_lock_timeout_before_the_mail_is_recovered(string $cleared, bool $grouped): void
    {
        $invoices = $this->readyGroup($grouped);
        $invoices->each(fn ($invoice) => $this->approve($invoice));
        DB::statement('set session innodb_lock_wait_timeout = 1');
        config(['database.connections.okp_second' => config('database.connections.'.DB::getDefaultConnection())]);
        $second = DB::connection('okp_second');
        $timeouts = 0;

        $this->onceClaimed(function () use ($second, $invoices) {
            $second->beginTransaction();
            $second->select('select * from order_invoices where id = ? for update', [$invoices->last()->id]);
        });
        $clear = fn () => $second->transactionLevel() && $second->rollBack();
        Event::listen(function (TransactionRolledBack $event) use (&$timeouts, $second, $cleared, $clear) {
            if ($event->connection !== $second && $second->transactionLevel()) {
                $timeouts++;
                if ($cleared === 'retry') {
                    $clear();
                }
            }
        });
        Event::listen(function (MessageLogged $event) use ($cleared, $clear) {
            if ($cleared === 'release' && str_contains($event->message, 'handoff failed before')) {
                $clear();
            }
        });

        $counts = $this->pass();
        $this->assertGreaterThan(0, $timeouts);
        $ids = $invoices->pluck('id');

        if ($cleared === 'retry') {
            $this->assertSame($invoices->count(), $counts['sent']);
            $this->assertCount(1, $this->mails());

            return;
        }

        $this->assertSame([], $this->mails());
        $this->assertSame($invoices->count(), $counts['failed']);
        $this->assertCount($invoices->count(), array_filter($this->cards, fn ($card) => str_contains($card, 'OK to pay needs attention')));
        $this->assertSame(['approved'], OrderInvoice::whereIn('id', $ids)->distinct()->pluck('approval_status')->all());

        if ($cleared === 'release') {
            $this->assertSame(0, OkayToPayDelivery::count());
            $this->assertSame([OkayToPay::QUEUED], OrderInvoice::whereIn('id', $ids)->distinct()->pluck('okp_status')->all());
            $this->assertSame($invoices->count(), $this->pass()['sent']);
            $this->assertCount(1, $this->mails());

            return;
        }

        $clear();
        $this->assertSame([OkayToPay::SENDING], OkayToPayDelivery::distinct()->pluck('status')->all());
        $this->assertStuckClaimsAreFlaggedOnce($invoices, 0);
    }

    /** @param  Collection<int, OrderInvoice>  $invoices */
    private function assertStuckClaimsAreFlaggedOnce(Collection $invoices, int $mails): void
    {
        $this->travel(OkayToPay::STUCK_AFTER_MINUTES - 1)->minutes();
        $this->assertSame(0, $this->pass()['stuck']);
        $this->cards = [];
        $this->travel(2)->minutes();

        // Even if sending has been turned off since.
        config(['leasing.okp_mode' => 'off', 'leasing.purchase_okp_mode' => 'off']);
        $this->assertSame($invoices->count(), $this->pass()['stuck']);
        config(['leasing.okp_mode' => 'auto', 'leasing.purchase_okp_mode' => 'auto']);
        $this->assertSame(0, $this->pass()['stuck']);

        $alerts = array_filter($this->cards, fn ($card) => str_contains($card, 'was interrupted'));
        $this->assertCount($invoices->count(), $alerts);
        foreach ($invoices as $invoice) {
            $this->assertSame(OkayToPay::UNCERTAIN, $invoice->fresh()->okp_status);
            $this->assertSame('pending', $invoice->fresh()->approval_status);
            $this->assertFalse(app(OkayToPay::class)->send($invoice->fresh()));
        }
        $this->assertSame([OkayToPay::UNCERTAIN], OkayToPayDelivery::distinct()->pluck('status')->all());
        $this->assertCount($mails, $this->mails());
    }

    /** @return array<string, array{bool}> */
    public static function singleAndGrouped(): array
    {
        return ['one' => [false], 'grouped' => [true]];
    }

    #[DataProvider('singleAndGrouped')]
    public function test_a_deadlock_before_the_mail_is_tried_again(bool $grouped): void
    {
        $invoices = $this->readyGroup($grouped);
        $rolledBack = 0;
        Event::listen(function (TransactionRolledBack $event) use (&$rolledBack) {
            $rolledBack++;
        });
        $this->onceClaimed(function () {
            $this->signal('claimed');
            $this->await('locked');
        });
        $last = $invoices->last();

        // Takes them the other way round, and has changed more rows, so it is
        // the handoff that MySQL rolls back.
        $results = $this->processes([function () use ($last) {
            DB::select('select 1');
            $this->await('claimed');
            DB::transaction(function () use ($last) {
                DB::table('okay_to_pay_identities')->insert(array_map(fn ($i) => [
                    'invoice_id' => 900000 + $i, 'invoice_key' => 'deadlock', 'created_at' => now(),
                ], range(1, 500)));
                DB::select('select * from order_invoices where id = ? for update', [$last->id]);
                $this->signal('locked');
                usleep(500000);
                DB::select('select * from orders where id = ? for update', [$last->order_id]);
            });

            return 'committed';
        }], function () use ($invoices, $grouped) {
            $sent = $grouped ? app(OkayToPay::class)->sendTogether($invoices) : (int) app(OkayToPay::class)->send($invoices->first());
            $this->assertSame($invoices->count(), $sent);
        });

        $this->assertSame(['committed'], $results);
        $this->assertSame(1, $rolledBack);
        $this->assertCount(1, $this->mails());
    }

    /** @return array<string, array{string, bool}> */
    public static function crashes(): array
    {
        $cases = [];
        foreach (['before the claim is committed', 'after the claim is committed', 'while the mail goes', 'after the mail has gone'] as $step) {
            $cases[$step] = [$step, false];
            $cases[$step.', grouped'] = [$step, true];
        }

        return $cases;
    }

    #[DataProvider('crashes')]
    public function test_a_crash_at_any_step_never_sends_twice(string $step, bool $grouped): void
    {
        $invoices = $this->readyGroup($grouped);
        $die = fn () => posix_kill(getmypid(), SIGKILL);

        $results = $this->processes([function () use ($step, $die) {
            match ($step) {
                'before the claim is committed' => OkayToPayDelivery::created($die),
                'after the claim is committed' => $this->onceClaimed($die),
                'while the mail goes' => $this->mailer($die),
                'after the mail has gone' => OkayToPayDelivery::updating(
                    fn ($delivery) => $delivery->status === OkayToPay::SENT ? $die() : null),
            };

            return $this->pass();
        }]);
        $this->assertSame([null], $results);
        // MySQL has let go of what it held.
        DB::transaction(fn () => Order::whereKey($invoices->first()->order_id)->lockForUpdate()->first());
        $mails = $step === 'after the mail has gone' ? 1 : 0;
        $this->assertCount($mails, $this->mails());

        if ($step === 'before the claim is committed') {
            $this->assertSame(0, OkayToPayDelivery::count());
            $this->assertSame($invoices->count(), $this->pass()['sent']);
            $this->assertCount(1, $this->mails());

            return;
        }

        $this->assertSame($invoices->count(), OkayToPayDelivery::where('status', OkayToPay::SENDING)->count());
        $this->assertSame(0, $this->pass()['sent']);
        $this->assertStuckClaimsAreFlaggedOnce($invoices, $mails);
    }

    public function test_a_failure_after_the_mail_has_gone_is_uncertain_at_once(): void
    {
        $invoice = $this->readyGroup(false)->first();
        OkayToPayDelivery::updating(function ($delivery) {
            if ($delivery->status === OkayToPay::SENT) {
                throw new \RuntimeException('Could not save');
            }
        });

        $this->assertSame(0, $this->pass()['sent']);
        $this->assertSame(0, $this->pass()['sent']);
        $this->assertSame(OkayToPay::UNCERTAIN, $invoice->fresh()->okp_status);
        $this->assertSame(OkayToPay::UNCERTAIN, OkayToPayDelivery::sole()->status);
        $this->assertCount(1, $this->mails());
        $this->assertCount(1, array_filter($this->cards, fn ($card) => str_contains($card, 'after the email was started')));
    }

    public function test_a_send_still_running_is_never_flagged_and_a_flagged_claim_is_never_sent(): void
    {
        $running = $this->readyGroup(false)->first();
        $flagged = null;
        $this->mailer(function () use (&$flagged) {
            $this->travel(OkayToPay::STUCK_AFTER_MINUTES + 1)->minutes();
            $flagged = $this->onSecond(fn () => $this->pass()['stuck']);
        });
        $this->assertTrue(app(OkayToPay::class)->send($running));
        $this->assertSame(0, $flagged);

        // Paused before the handoff for long enough to be flagged.
        $paused = $this->ready('INV-PAUSED');
        $this->travel(1)->seconds();
        $this->onceClaimed(function () use (&$flagged) {
            $this->travel(OkayToPay::STUCK_AFTER_MINUTES + 1)->minutes();
            $flagged = $this->onSecond(fn () => $this->pass()['stuck']);
        });
        $this->assertFalse(app(OkayToPay::class)->send($paused));
        $this->assertSame(1, $flagged);
        $this->assertSame(OkayToPay::UNCERTAIN, $paused->fresh()->okp_status);
        $this->assertCount(1, $this->mails());
    }

    public function test_edits_approvals_and_sends_of_one_order_do_not_deadlock(): void
    {
        $first = $this->ready('INV-A');
        $second = $this->ready('INV-A2', order: $first->order);
        $this->travel(1)->seconds();
        $deadlocks = fn () => (int) DB::scalar("select `count` from information_schema.innodb_metrics where name = 'lock_deadlocks'");
        $before = $deadlocks();
        $ids = [$first->id, $second->id];

        $repeat = fn (Closure $work) => function () use ($work) {
            DB::select('select 1');
            $this->await('go');
            for ($i = 0; $i < 10; $i++) {
                try {
                    $work($i);
                } catch (ValidationException) {
                    // Refused, which is an answer.
                }
            }

            return 'done';
        };
        $actor = User::factory()->superuser()->create();
        $results = $this->processes([
            $repeat(fn ($i) => Order::find($first->order_id)->update(['quote_total' => 10000 + $i])),
            $repeat(fn ($i) => PurchaseOrder::find($this->po->id)->update(['status' => $i % 2 ? 'open' : 'amended'])),
            $repeat(function ($i) use ($ids, $actor) {
                $this->actingAs($actor);
                app(InvoiceApproval::class)->apply(OrderInvoice::find($ids[$i % 2]), $actor, ['approval_status' => 'approved']);
            }),
            $repeat(function () {
                if ($this->pass()['failed']) {
                    throw new \RuntimeException('The pass failed');
                }
            }),
        ], fn () => $this->signal('go'));

        $this->assertSame(['done', 'done', 'done', 'done'], $results);
        $this->assertSame($before, $deadlocks());
        $this->assertLessThanOrEqual(2, count($this->mails()));
    }

    /** @return array<string, array{bool, bool}> */
    public static function failures(): array
    {
        return [
            'a held lease' => [true, false],
            'a queued lease' => [true, true],
            'a held purchase' => [false, false],
            'a queued purchase' => [false, true],
        ];
    }

    #[DataProvider('failures')]
    public function test_a_pass_carries_on_after_one_fails_and_alerts_once(bool $lease, bool $queued): void
    {
        $bad = $queued ? $this->ready('INV-BAD', $lease) : $this->invoice('INV-BAD', $lease);
        $good = [$this->ready('INV-GOOD-1', true), $this->ready('INV-GOOD-2')];
        $this->travel(1)->seconds();
        if (! $queued) {
            // So the pass has something to save.
            DB::table('order_invoices')->where('id', $bad->id)->update(['okp_reasons' => json_encode(['Out of date'])]);
        }
        DB::statement('set session innodb_lock_wait_timeout = 1');
        config(['database.connections.okp_second' => config('database.connections.'.DB::getDefaultConnection())]);
        $second = DB::connection('okp_second');
        $second->beginTransaction();
        $second->select('select * from order_invoices where id = ? for update', [$bad->id]);

        $counts = $this->pass();
        $this->assertSame([2, 1], [$counts['sent'], $counts['failed']]);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame(1, $this->pass()['failed']);
        $second->rollBack();

        foreach ($good as $invoice) {
            $this->assertSame(OkayToPay::SENT, $invoice->fresh()->okp_status);
        }
        $this->assertCount(1, array_filter($this->cards, fn ($card) => str_contains($card, 'OK to pay needs attention')));
        $this->assertFalse(OkayToPayDelivery::where('invoice_id', $bad->id)->exists());
        $this->assertSame((int) $queued, $this->pass()['sent']);
        $this->assertCount($queued ? 3 : 2, $this->mails());
    }

    public function test_a_missing_lock_row_stops_the_pass_with_one_alert(): void
    {
        $queued = $this->ready('INV-A');
        $this->travel(1)->seconds();
        $before = $queued->fresh()->getAttributes();
        DB::table('okay_to_pay_locks')->delete();

        $this->artisan('snipeit:okay-to-pay')->assertFailed();
        $this->artisan('snipeit:okay-to-pay')->assertFailed();

        $this->assertSame([], $this->mails());
        $this->assertSame($before, $queued->fresh()->getAttributes());
        $this->assertSame(0, DB::table('okay_to_pay_locks')->count());
        $this->assertCount(1, $this->cards);
        $this->assertStringContainsString('claim lock is missing', $this->cards[0]);

        DB::table('okay_to_pay_locks')->insert(['name' => 'claims']);
        $this->artisan('snipeit:okay-to-pay')->assertSuccessful();
        $this->assertCount(1, $this->mails());
    }

    /** @return array<string, array{bool}> */
    public static function leaseAndPurchase(): array
    {
        return ['lease' => [true], 'purchase' => [false]];
    }

    /** Whether the code now running was called, at any depth, by this method. */
    private function calledBy(string $method, string $class = OkayToPay::class): bool
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (($frame['class'] ?? null) === $class && $frame['function'] === $method) {
                return true;
            }
        }

        return false;
    }

    private function assertSentAndStillApproved(OrderInvoice $approved): void
    {
        $now = $approved->fresh();
        $this->assertSame(OkayToPay::SENT, $now->okp_status);
        $this->assertNotNull($now->okp_sent_at);
        $this->assertSame('approved', $now->approval_status);
        $this->assertSame($approved->approved_by, $now->approved_by);
        $this->assertEquals($approved->approved_at, $now->approved_at);
        $this->assertSame(OkayToPay::SENT, OkayToPayDelivery::where('invoice_id', $approved->id)->sole()->status);
        $this->assertCount(1, $this->mails());
    }

    /**
     * The other pass finds the claim, so it reserves nothing. Any reset it
     * then makes waits for the first one's locks, and is saved after its send.
     */
    #[DataProvider('leaseAndPurchase')]
    public function test_an_overlapping_pass_cannot_clear_the_approval_of_a_sent_invoice(bool $lease): void
    {
        $invoice = $this->readyGroup(false, $lease)->first();
        $this->approve($invoice);
        $approved = $invoice->fresh();
        $this->assertNotNull($approved->approved_by);

        $this->onceClaimed(function () {
            $this->signal('claimed');
            $this->await('reset');
        });
        $this->mailer(function () {
            $this->signal('mailing');
            usleep(500000);
        });

        $results = $this->processes([function () {
            DB::connection()->beforeExecuting(function (string $sql) {
                static $reserving = false, $resetting = false;
                if (! $reserving && $this->calledBy('reserve')) {
                    $reserving = true;
                    $this->signal('prepared');
                    $this->await('claimed');
                } elseif (! $resetting && str_starts_with($sql, 'update `order_invoices`') && str_contains($sql, '`approval_status`')) {
                    $resetting = true;
                    $this->signal('reset');
                    $this->await('mailing');
                }
            });
            $counts = $this->pass();
            $this->signal('reset');

            return [$counts['sent'], $counts['failed']];
        }], function () {
            $this->await('prepared');
            $this->assertSame(1, $this->pass()['sent']);
        });

        $this->assertSame([[0, 0]], $results);
        $this->assertSentAndStillApproved($approved);
    }

    /** @return array<string, array{string, bool}> */
    public static function staleSteps(): array
    {
        $cases = [];
        foreach (['lease' => true, 'purchase' => false] as $name => $lease) {
            $cases["$name, listed by the pass"] = ['listed', $lease];
            $cases["$name, part way through being considered"] = ['considered', $lease];
        }

        return $cases;
    }

    /** One connection reads the invoice, and another sends it before the first saves. */
    #[DataProvider('staleSteps')]
    public function test_a_stale_copy_cannot_undo_a_send(string $step, bool $lease): void
    {
        $invoice = $this->readyGroup(false, $lease)->first();
        // Not approved when listed: one that is due by itself is checked again
        // before it is sent, and that could hold it.
        if ($step === 'considered') {
            $this->approve($invoice);
        }
        $stale = $invoice->fresh();
        $approved = null;

        $sent = null;
        DB::connection()->beforeExecuting(function () use ($step, $invoice, &$sent, &$approved) {
            $now = $step === 'listed'
                ? $this->calledBy('prepare')
                // Past its check for a claim, and before anything is locked.
                : $this->calledBy('consider') && $this->calledBy('blocked', OkayToPayHistory::class)
                    && ! $this->calledBy('reconcile', OkayToPayFlowEvidence::class);
            if ($sent === null && $now && DB::getDefaultConnection() !== 'okp_second' && DB::transactionLevel() === 0) {
                $sent = 0;
                $sent = $this->onSecond(function () use ($invoice, &$approved) {
                    $sent = $this->pass()['sent'];
                    $approved = OrderInvoice::find($invoice->id);

                    return $sent;
                });
            }
        });

        $step === 'listed' ? $this->assertSame(0, $this->pass()['failed']) : app(OkayToPay::class)->consider($stale);

        $this->assertSame(1, $sent);
        // On the connection that was behind, not the one that sent it.
        $this->assertSentAndStillApproved($approved->setConnection(DB::getDefaultConnection()));
        $this->assertSame($step === 'considered', $approved->approved_by !== null);
    }

    #[DataProvider('sends')]
    public function test_failing_to_read_an_invoice_after_its_send_changes_nothing(bool $grouped, bool $lease): void
    {
        // Reviewed sends post a card, which reads the invoice again.
        config(['leasing.okp_review_hours' => 24, 'leasing.purchase_okp_review_hours' => 24]);
        $invoices = $this->readyGroup($grouped, $lease);
        $invoices->each(fn ($invoice) => $this->approve($invoice));
        $this->cards = [];

        $committed = false;
        $failed = 0;
        Event::listen(function (TransactionCommitted $event) use (&$committed) {
            $committed = $committed || ($event->connection->transactionLevel() === 0 && $this->mails() !== []);
        });
        DB::connection()->beforeExecuting(function (string $sql) use (&$committed, &$failed) {
            if ($committed && str_starts_with($sql, 'select * from `order_invoices`')) {
                $failed++;
                throw new \RuntimeException('Could not read it');
            }
        });

        $this->artisan('snipeit:okay-to-pay')->expectsOutputToContain('sent='.$invoices->count())->assertSuccessful();
        $committed = false;
        // Otherwise nothing after the commit was tested.
        $this->assertGreaterThan(0, $failed);
        $this->assertSame([], array_filter($this->cards, fn ($card) => str_contains($card, 'needs attention')));
        $this->assertSame([OkayToPay::SENT], OkayToPayDelivery::distinct()->pluck('status')->all());
        foreach ($invoices as $invoice) {
            $this->assertSame([OkayToPay::SENT, 'approved'], array_values($invoice->fresh()->only(['okp_status', 'approval_status'])));
        }
    }

    public function test_the_command_fails_if_anything_did_and_the_next_one_still_runs(): void
    {
        $bad = $this->ready('INV-BAD');
        $good = $this->ready('INV-GOOD');
        $this->travel(1)->seconds();
        DB::statement('set session innodb_lock_wait_timeout = 1');
        config(['database.connections.okp_second' => config('database.connections.'.DB::getDefaultConnection())]);
        $second = DB::connection('okp_second');
        $second->beginTransaction();
        $second->select('select * from order_invoices where id = ? for update', [$bad->id]);

        $this->artisan('snipeit:okay-to-pay')->expectsOutputToContain('failed=1')->assertFailed();
        $this->assertSame(OkayToPay::SENT, $good->fresh()->okp_status);
        $second->rollBack();

        // How the scheduler ends a run: whatever it returned, the next can start.
        $event = collect($this->app->make(Schedule::class)->events())
            ->sole(fn ($event) => str_contains((string) $event->command, 'snipeit:okay-to-pay'));
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->mutex->create($event));
        $this->assertTrue($event->shouldSkipDueToOverlapping());
        $event->finish($this->app, 1);
        $this->assertFalse($event->mutex->exists($event));

        $this->artisan('snipeit:okay-to-pay')->expectsOutputToContain('sent=1')->assertSuccessful();
    }

    public function test_an_uncertain_send_also_makes_the_command_fail(): void
    {
        $this->readyGroup(false);
        $this->mailer(fn () => throw new \RuntimeException('Connection lost'));

        $this->artisan('snipeit:okay-to-pay')->expectsOutputToContain('failed=1')->assertFailed();
        $this->assertSame(OkayToPay::UNCERTAIN, OkayToPayDelivery::sole()->status);
        $this->artisan('snipeit:okay-to-pay')->assertSuccessful();
    }

    public function test_tables_are_only_put_back_in_a_test_database(): void
    {
        self::refuseUnlessForTests('testing', 'snipeit_test');
        self::refuseUnlessForTests('testing', 'snipeit_test_4');

        foreach ([['testing', 'snipeit'], ['testing', 'snipeit_testing'], ['testing', 'test_snipeit'], ['testing', ''],
            ['testing', "snipeit_test\n"], ['production', 'snipeit_test'], ['local', 'snipeit_test_1']] as [$environment, $database]) {
            try {
                self::refuseUnlessForTests($environment, $database);
            } catch (\RuntimeException $e) {
                $this->assertStringStartsWith('Refusing', $e->getMessage());

                continue;
            }
            $this->fail("Allowed $database in $environment");
        }
    }

    private function undoMigration(): void
    {
        (require database_path('migrations/'.self::MIGRATION.'.php'))->down();
        DB::table('migrations')->where('migration', self::MIGRATION)->delete();
    }

    private function redoMigration(): void
    {
        if (! DB::table('migrations')->where('migration', self::MIGRATION)->exists()) {
            $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        }
    }

    public function test_two_containers_starting_at_once_migrate_once(): void
    {
        $this->invoice('INV-A', true);
        $this->undoMigration();

        try {
            $job = function () {
                DB::select('select 1');
                $this->await('go');

                return $this->app->make(Kernel::class)->call('snipeit:migrate');
            };
            $this->assertSame([0, 0], $this->processes([$job, $job], fn () => $this->signal('go')));
            $this->assertSame(1, DB::table('migrations')->where('migration', self::MIGRATION)->count());
            $this->assertSame(1, DB::table('okay_to_pay_locks')->count());
            $this->assertSame(1, DB::table('okay_to_pay_flows')->count());
        } finally {
            $this->redoMigration();
        }
    }

    public function test_a_container_that_cannot_get_its_turn_runs_no_migrations(): void
    {
        $this->undoMigration();

        try {
            $this->onSecond(fn () => DB::scalar('select get_lock(?, 0)', [
                'snipeit_migrate:'.substr(hash('sha256', DB::getDatabaseName()), 0, 32)]));
            $this->artisan('snipeit:migrate', ['--wait' => 0])->assertFailed();
            $this->assertFalse(Schema::hasTable('okay_to_pay_locks'));

            DB::purge('okp_second');
            $this->artisan('snipeit:migrate', ['--wait' => 5])->assertSuccessful();
            $this->assertTrue(Schema::hasTable('okay_to_pay_locks'));
        } finally {
            $this->redoMigration();
        }
    }

    public function test_a_lease_approved_but_unsent_at_the_backfill_stays_held_for_a_person(): void
    {
        $lease = $this->ready('INV-A', true);
        $this->approve($lease);
        $this->undoMigration();
        $this->redoMigration();

        $record = DB::table('okay_to_pay_flows')->where('invoice_id', $lease->id)->sole();
        $this->assertSame([OkayToPayFlow::LEASE, 0], [$record->flow, (int) $record->lessor_id]);

        $this->travel(1)->seconds();
        $this->assertSame(0, $this->pass()['sent']);
        $this->assertSame(OkayToPay::HELD, $lease->fresh()->okp_status);
        $this->assertSame([], $this->mails());
        $this->assertSame(0, OkayToPayDelivery::count());
    }

    public function test_a_row_the_backfill_cannot_work_out_is_unknown_and_logged(): void
    {
        $good = $this->ready('INV-GOOD', true);
        $bad = $this->ready('INV-BAD', true);
        $acceptance = app(OkayToPayAcceptance::class)->latest($bad);
        DB::table('okay_to_pay_deliveries')->insert([
            'invoice_id' => $bad->id, 'invoice_key' => 'bad-key', 'acceptance_id' => $acceptance->id,
            'fingerprint' => $acceptance->fingerprint, 'status' => 'sent', 'recipients' => 'lessor@lessor.test', 'cc' => '',
            'payload' => '{}', 'payload_digest' => '', 'routing_digest' => '', 'claimed_at' => now(),
        ]);
        // The schedule is a list where it should be text.
        $snapshot = $acceptance->snapshot;
        $snapshot['order'][6] = ['not', 'text'];
        DB::table($acceptance->getTable())->where('id', $acceptance->id)->update(['snapshot' => json_encode($snapshot)]);
        $this->undoMigration();

        $logged = [];
        Event::listen(function (MessageLogged $event) use (&$logged) {
            $logged[] = $event->message;
        });
        $this->redoMigration();

        $this->assertCount(1, array_filter($logged, fn ($message) => str_contains($message, 'so it is unknown')));
        $claim = OkayToPayDelivery::sole();
        $this->assertSame([OkayToPayFlow::LEASE, 0], [$claim->flow, $claim->lessor_id]);
        $this->assertGreaterThan(0, DB::table('okay_to_pay_flows')->where('invoice_id', $good->id)->sole()->lessor_id);
    }

    public function test_a_database_error_in_the_backfill_is_not_hidden(): void
    {
        $this->ready('INV-A', true);
        $this->undoMigration();
        Schema::rename('action_logs', 'action_logs_away');

        try {
            $this->expectException(QueryException::class);
            Artisan::call('migrate', ['--force' => true]);
        } finally {
            Schema::rename('action_logs_away', 'action_logs');
            $this->redoMigration();
        }
    }
}
