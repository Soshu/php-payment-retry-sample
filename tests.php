<?php
declare(strict_types=1);

use Demo\{Gateway, PaymentStore, PaymentService, PaymentAction, SqlitePaymentStore};

require __DIR__ . '/Payment.php';

final class FakeGateway implements Gateway
{
    public int $calls = 0;
    public int $charges = 0;
    public bool $timeoutAfterAcceptance = false;
    private array $accepted = [];

    public function submit(string $key, int $cents): string
    {
        $this->calls++;
        if (!isset($this->accepted[$key])) {
            $this->charges++;
            $this->accepted[$key] = ['cents' => $cents, 'ref' => 'fake-' . $this->charges];
        }
        if ($this->accepted[$key]['cents'] !== $cents) {
            throw new RuntimeException('Idempotency key reused with different inputs');
        }
        if ($this->timeoutAfterAcceptance) {
            $this->timeoutAfterAcceptance = false;
            throw new RuntimeException('private gateway timeout');
        }
        return $this->accepted[$key]['ref'];
    }
}

final class FaultyStore implements PaymentStore
{
    public bool $failAcceptance = false;
    public bool $failAudit = false;

    public function __construct(private PaymentStore $inner) {}
    public function claim(string $invoice, int $cents): array
    {
        return $this->inner->claim($invoice, $cents);
    }
    public function accept(string $invoice, string $reference): void
    {
        if ($this->failAcceptance) {
            $this->failAcceptance = false;
            throw new RuntimeException('private database write failure');
        }
        $this->inner->accept($invoice, $reference);
    }
    public function audit(string $invoice): void
    {
        if ($this->failAudit) {
            $this->failAudit = false;
            throw new RuntimeException('private audit failure');
        }
        $this->inner->audit($invoice);
    }
}

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $message);
    }
}

function fixture(): array
{
    $db = new PDO('sqlite::memory:');
    $store = new FaultyStore(new SqlitePaymentStore($db));
    $gateway = new FakeGateway();
    $logs = new ArrayObject();
    $action = new PaymentAction(new PaymentService($store, $gateway), static function (array $record) use ($logs): void {
        $logs->append($record);
    });
    return [$db, $store, $gateway, $logs, $action];
}

function auditCount(PDO $db): int
{
    return (int) $db->query('SELECT COUNT(*) FROM audit_events')->fetchColumn();
}

$tests = [
    'duplicate submissions do not charge twice' => static function (): void {
        [$db, , $gateway, , $submit] = fixture();
        $first = $submit('sample-1', 1500);
        $second = $submit('sample-1', 1500);
        check($first === $second && $first['http'] === 202, 'same acceptance response');
        check($gateway->charges === 1 && $gateway->calls === 1, 'one provider request');
        check(auditCount($db) === 1, 'one audit row');
    },
    'provider accepts then times out' => static function (): void {
        [$db, , $gateway, $logs, $submit] = fixture();
        $gateway->timeoutAfterAcceptance = true;
        check($submit('sample-2', 1500)['http'] === 503, 'unknown outcome');
        check($submit('sample-2', 1500)['http'] === 202, 'retry resolves operation');
        check($gateway->charges === 1 && $gateway->calls === 2, 'same provider key reused');
        check(count($logs) === 1 && auditCount($db) === 1, 'recorded once');
    },
    'local acceptance write fails after provider accepts' => static function (): void {
        [$db, $store, $gateway, , $submit] = fixture();
        $store->failAcceptance = true;
        check($submit('sample-3', 1500)['http'] === 503, 'local write failed');
        check($submit('sample-3', 1500)['http'] === 202, 'retry resolves operation');
        check($gateway->charges === 1 && $gateway->calls === 2, 'stable stored key');
        check(auditCount($db) === 1, 'audit recovered');
    },
    'audit failure after persisted acceptance' => static function (): void {
        [$db, $store, $gateway, $logs, $submit] = fixture();
        $store->failAudit = true;
        $failed = $submit('sample-4', 1500);
        check($failed['http'] === 503, 'temporary failure');
        check(!str_contains(json_encode($failed, JSON_THROW_ON_ERROR), 'private audit failure'), 'no internal message in response');
        check($logs[0]['incident'] === $failed['body']['incident'], 'customer incident correlates to private log');
        check($submit('sample-4', 1500)['http'] === 202, 'audit retry');
        check($gateway->calls === 1 && $gateway->charges === 1, 'provider not retried');
        check(auditCount($db) === 1, 'audit eventually recorded');
    },
    'conflicting amounts and invalid input are rejected' => static function (): void {
        [, , $gateway, , $submit] = fixture();
        check($submit('sample-5', 1500)['http'] === 202, 'valid invoice');
        check($submit('sample-5', 1700)['http'] === 409, 'no changed amount');
        check($submit('sample-6', 0)['http'] === 400, 'no invalid amount');
        check($gateway->charges === 1, 'no extra charge');
    },
];

foreach ($tests as $name => $case) {
    $case();
    echo "PASS: $name\n";
}
echo count($tests) . " tests passed.\n";
