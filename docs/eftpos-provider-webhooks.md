# EFTPOS provider webhook contract

ANERP accepts provider callbacks at `POST /webhooks/eftpos/{provider-slug}`.

## Configuration

Set `EFTPOS_WEBHOOK_SECRETS` to a JSON object mapping the lowercase provider slug to a dedicated random secret of at least 32 characters:

```dotenv
EFTPOS_WEBHOOK_SECRETS='{"example-acquirer":"replace-with-a-unique-32-plus-character-secret"}'
```

Do not reuse a production API key as the webhook signing secret. Keep secrets in the deployment secret store, not source control.

## Signature

Send the raw UTF-8 JSON request body with:

```http
Content-Type: application/json
X-ANERP-Signature: sha256=<lowercase-hex-hmac>
```

The signature is HMAC-SHA256 over the exact raw request bytes. ANERP compares it in constant time. Requests without a configured provider secret or a valid signature are rejected.

## Event body

```json
{
  "event_id": "acquirer-unique-event-id",
  "event_type": "authorization.approved",
  "pos_transaction_id": 12345,
  "provider_reference": "provider-transaction-reference",
  "terminal_id": "terminal-001",
  "authorization_code": "AUTH-123",
  "amount": 120.00,
  "currency": "PGK",
  "occurred_at": "2026-12-01T10:15:00+10:00"
}
```

Supported event types: `authorization.approved`, `authorization.declined`, `reversal.confirmed`, and `reversal.failed`. The internal ANERP transaction ID is required to avoid ambiguous transaction-number matches across companies. Amount and currency are required and checked against the POS transaction; only PGK callbacks are currently accepted.

## Processing and accounting safety

- Provider event IDs are unique per provider. An exact replay is acknowledged without applying the state change twice; reuse of an event ID with a different payload returns HTTP 409.
- Each event is stored with its SHA-256 payload hash, verified-signature flag, provider timestamp and processing result. PAN, CVV, track data and full card payloads must never be sent to ANERP.
- A declined authorization or a reversal confirmed after a settlement is flagged for finance reconciliation. A reversal before settlement is excluded from future settlement selection.
- Webhooks update provider status and audit history only. They never create journals, reverse customer receipts, issue credit notes or create bank transactions. Those actions require a separate authorized ANERP workflow.
- This is a stable integration contract, not a claim that a particular bank/acquirer API is connected. A provider adapter must translate the provider's signed callbacks into this contract.


## Post-settlement chargeback accounting

A signed \`reversal.confirmed\` event received after a posted settlement is only flagged for reconciliation; it does not create accounting entries. Finance users with \`finance.create\` raise a reversal case against that exact verified event and the original posted settlement. The case records provider/case references, reason code and narrative, evidence reference, chargeback date, amount and provider fee. Only a different user with \`finance.post\` can approve and post it.

Posting creates a new balanced journal: debit EFTPOS clearing (account 1160) for the reversed sale amount, debit merchant-fee expense (6450) for any provider fee, and credit the original settlement bank ledger for the total bank debit. A corresponding unreconciled outbound bank transaction is created. The original POS receipt, settlement journal and settlement record are never edited. The case amount is capped by the remaining transaction value and the provider event can be used only once. This workflow records evidence references; it does not upload or store cardholder data.


## Finance reconciliation report

Finance users can open \`/finance/eftpos-reconciliation\` for a company- and active-branch-scoped period report. It lists eligible POS transactions not reserved by a settlement batch, declined/reversed transactions blocked from settlement, draft and posted batches, line-to-gross variances, bank-deposit variances and reconciliation state, post-settlement reversal cases, and provider webhook events flagged for manual review. A CSV export is available from the same filtered report.

The pending-bank metric includes the unreconciled bank transactions created by posted EFTPOS settlement batches and posted reversal cases within the selected date range. It does not claim to reconcile external bank statements or independently verify provider payouts; finance must still match these transactions to the actual bank statement.
