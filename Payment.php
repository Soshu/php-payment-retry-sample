<?php
declare(strict_types=1);

namespace Demo;

use PDO;
use RuntimeException;
use Throwable;

final class Conflict extends RuntimeException {}

interface Gateway
{
    /** Repeating a key with identical inputs must not create a second charge. */
    public function submit(string $key, int $cents): string;
}

interface PaymentStore
{
    /** Persist a stable operation before making any external request. */
    public function claim(string $invoice, int $cents): array;
    public function accept(string $invoice, string $reference): void;
    public function audit(string $invoice): void;
}

final class SqlitePaymentStore implements PaymentStore
{
    public function __construct(private PDO $db)
    {
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec('PRAGMA busy_timeout = 5000');
        $db->exec(
            'CREATE TABLE IF NOT EXISTS payments (
                invoice TEXT PRIMARY KEY,
                cents INTEGER NOT NULL CHECK(cents > 0),
                operation_key TEXT NOT NULL UNIQUE,
                provider_reference TEXT
            )'
        );
        $db->exec(
            'CREATE TABLE IF NOT EXISTS audit_events (
                invoice TEXT PRIMARY KEY,
                event TEXT NOT NULL
            )'
        );
    }

    public function claim(string $invoice, int $cents): array
    {
        $insert = $this->db->prepare(
            'INSERT INTO payments (invoice, cents, operation_key) VALUES (?, ?, ?)
             ON CONFLICT(invoice) DO NOTHING'
        );
        $insert->execute([$invoice, $cents, bin2hex(random_bytes(16))]);

        $read = $this->db->prepare('SELECT * FROM payments WHERE invoice = ?');
        $read->execute([$invoice]);
        $row = $read->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new RuntimeException('Payment operation could not be loaded');
        }
        if ((int) $row['cents'] !== $cents) {
            throw new Conflict('Conflicting amount for existing invoice');
        }
        return $row;
    }

    public function accept(string $invoice, string $reference): void
    {
        // Persist acceptance first, independently of ancillary records.
        $write = $this->db->prepare(
            'UPDATE payments SET provider_reference = ?
             WHERE invoice = ? AND provider_reference IS NULL'
        );
        $write->execute([$reference, $invoice]);

        // A concurrent retry must agree on the same provider reference.
        $read = $this->db->prepare('SELECT provider_reference FROM payments WHERE invoice = ?');
        $read->execute([$invoice]);
        if ($read->fetchColumn() !== $reference) {
            throw new RuntimeException('Inconsistent payment acceptance');
        }
    }

    public function audit(string $invoice): void
    {
        $write = $this->db->prepare(
            "INSERT INTO audit_events (invoice, event) VALUES (?, 'payment_accepted')
             ON CONFLICT(invoice) DO NOTHING"
        );
        $write->execute([$invoice]);
    }
}

final class PaymentService
{
    public function __construct(private PaymentStore $store, private Gateway $gateway) {}

    public function submit(string $invoice, int $cents): array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $invoice) || $cents < 1) {
            throw new \InvalidArgumentException('Invalid payment request');
        }

        $row = $this->store->claim($invoice, $cents);

        // If the provider accepted but the local write failed, retry with
        // the same durable key. Never generate a new key on a retry.
        $reference = $row['provider_reference'];
        if ($reference === null) {
            $reference = $this->gateway->submit($row['operation_key'], $cents);
            if ($reference === '') {
                throw new RuntimeException('Missing provider reference');
            }
            $this->store->accept($invoice, $reference);
        }

        // Ancillary work is idempotent and can be retried independently.
        $this->store->audit($invoice);
        return ['status' => 'accepted', 'reference' => $reference];
    }
}

/** A small HTTP-boundary example; error details go only to a private log. */
final class PaymentAction
{
    public function __construct(private PaymentService $service, private \Closure $logger) {}

    public function __invoke(string $invoice, int $cents): array
    {
        try {
            return ['http' => 202, 'body' => $this->service->submit($invoice, $cents)];
        } catch (Conflict $error) {
            return ['http' => 409, 'body' => ['message' => 'Invoice payment already has a different amount.']];
        } catch (\InvalidArgumentException $error) {
            return ['http' => 400, 'body' => ['message' => 'Invalid payment request.']];
        } catch (Throwable $error) {
            $incident = bin2hex(random_bytes(8));
            try {
                // Do not write request payloads, secrets or raw gateway responses.
                ($this->logger)(['incident' => $incident, 'exception' => get_class($error)]);
            } catch (Throwable) {
                // The response must still not expose the internal error.
            }
            return ['http' => 503, 'body' => [
                'message' => 'Payment status could not be verified. Please try again.',
                'incident' => $incident,
            ]];
        }
    }
}
