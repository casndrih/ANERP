<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PosEftposWebhookController extends Controller
{
    private const EVENT_TYPES = [
        'authorization.approved' => 'authorized',
        'authorization.declined' => 'declined',
        'reversal.confirmed' => 'reversed',
        'reversal.failed' => 'reversal_failed',
    ];

    public function receive(Request $request, string $provider)
    {
        $provider = Str::slug($provider);
        abort_if($provider === '', 404);

        $secrets = config('eftpos.webhook_secrets', []);
        $secret = is_array($secrets) ? ($secrets[$provider] ?? null) : null;
        abort_unless(is_string($secret) && strlen($secret) >= 32, 503, 'EFTPOS webhook integration is not configured for this provider.');

        $raw = $request->getContent();
        $signature = (string) $request->header('X-ANERP-Signature', '');
        $expected = hash_hmac('sha256', $raw, $secret);
        abort_unless($signature !== '' && hash_equals($expected, strtolower(str_replace('sha256=', '', $signature))), 401, 'Invalid EFTPOS webhook signature.');

        $payload = json_decode($raw, true);
        if (!is_array($payload)) {
            throw ValidationException::withMessages(['payload' => 'Webhook body must be a valid JSON object.']);
        }

        $data = validator($payload, [
            'event_id' => ['required', 'string', 'max:160'],
            'event_type' => ['required', 'string', 'in:authorization.approved,authorization.declined,reversal.confirmed,reversal.failed'],
            'pos_transaction_id' => ['required', 'integer', 'min:1'],
            'provider_reference' => ['nullable', 'string', 'max:120'],
            'terminal_id' => ['nullable', 'string', 'max:80'],
            'authorization_code' => ['nullable', 'string', 'max:120'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'currency' => ['required', 'string', 'size:3'],
            'occurred_at' => ['nullable', 'date'],
        ])->validate();

        $hash = hash('sha256', $raw);
        $result = DB::transaction(function () use ($provider, $data, $hash) {
            $existing = DB::table('pos_eftpos_provider_events')
                ->where('provider', $provider)->where('event_id', $data['event_id'])
                ->lockForUpdate()->first();
            if ($existing) {
                abort_unless(hash_equals($existing->payload_sha256, $hash), 409,
                    'This provider event ID was already used with a different payload.');
                return ['duplicate' => true, 'processing_status' => $existing->processing_status];
            }

            $transaction = DB::table('pos_transactions')
                ->where('id', $data['pos_transaction_id'])
                ->where('payment_method', 'eftpos')
                ->lockForUpdate()->first();
            abort_unless($transaction, 404, 'The referenced ANERP EFTPOS transaction was not found.');
            abort_unless(Str::slug((string) $transaction->eftpos_provider) === $provider, 409,
                'Webhook provider does not match the POS transaction provider.');
            if (isset($data['amount']) && abs((float) $data['amount'] - (float) $transaction->amount) > 0.009) {
                abort(409, 'Provider event amount does not match the posted POS transaction.');
            }
            if (isset($data['currency']) && strtoupper($data['currency']) !== 'PGK') {
                abort(422, 'ANERP POS EFTPOS callbacks currently accept PGK transactions only.');
            }

            $nextStatus = self::EVENT_TYPES[$data['event_type']];
            $currentStatus = $transaction->eftpos_provider_status;
            $needsReconciliation = false;
            if ($data['event_type'] === 'authorization.declined') {
                $needsReconciliation = true;
            }
            if ($data['event_type'] === 'reversal.confirmed') {
                $settled = DB::table('pos_eftpos_settlement_lines as lines')
                    ->join('pos_eftpos_settlements as settlements', 'settlements.id', '=', 'lines.pos_eftpos_settlement_id')
                    ->where('lines.pos_transaction_id', $transaction->id)
                    ->where('settlements.status', 'posted')->exists();
                if ($settled) {
                    $nextStatus = 'reversed_after_settlement';
                    $needsReconciliation = true;
                }
            }
            if (in_array($currentStatus, ['reversed', 'reversed_after_settlement'], true)
                && !in_array($nextStatus, ['reversed', 'reversed_after_settlement'], true)) {
                abort(409, 'A reversed EFTPOS transaction cannot transition back to an authorization state.');
            }
            if ($currentStatus === 'declined' && $nextStatus === 'authorized') {
                abort(409, 'A declined EFTPOS transaction cannot be authorized by a later callback.');
            }

            $now = now();
            DB::table('pos_eftpos_provider_events')->insert([
                'provider' => $provider,
                'event_id' => $data['event_id'],
                'pos_transaction_id' => $transaction->id,
                'transaction_number' => $transaction->transaction_number,
                'event_type' => $data['event_type'],
                'provider_reference' => $data['provider_reference'] ?? null,
                'event_status' => $nextStatus,
                'amount' => $data['amount'] ?? null,
                'currency' => isset($data['currency']) ? strtoupper($data['currency']) : null,
                'payload_sha256' => $hash,
                'signature_verified' => true,
                'processing_status' => $needsReconciliation ? 'needs_reconciliation' : 'processed',
                'processing_message' => $needsReconciliation
                    ? 'Provider reported a decline or a reversal after settlement. Finance reconciliation is required; no accounting entries were changed.'
                    : 'Verified provider event recorded. Accounting was not changed by the webhook.',
                'provider_occurred_at' => $data['occurred_at'] ?? null,
                'received_at' => $now,
                'processed_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('pos_transactions')->where('id', $transaction->id)->update([
                'eftpos_provider_reference' => $data['provider_reference'] ?? $transaction->eftpos_provider_reference,
                'eftpos_provider_status' => $nextStatus,
                'eftpos_provider_event_at' => $data['occurred_at'] ?? $now,
                'eftpos_terminal_id' => $data['terminal_id'] ?? $transaction->eftpos_terminal_id,
                'eftpos_authorization_code' => $data['authorization_code'] ?? $transaction->eftpos_authorization_code,
                'updated_at' => $now,
            ]);

            return ['duplicate' => false, 'processing_status' => $needsReconciliation ? 'needs_reconciliation' : 'processed'];
        }, 3);

        return response()->json([
            'accepted' => true,
            'duplicate' => $result['duplicate'],
            'processing_status' => $result['processing_status'],
        ], 200);
    }
}
