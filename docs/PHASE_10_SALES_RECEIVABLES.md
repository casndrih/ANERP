# Phase 10 — Sales, POS and customer receivables

## Implemented
- Customer receipts are tenant- and branch-scoped and must use an active bank account belonging to the receipt branch.
- Receipts are created as drafts; the creator cannot post their own receipt.
- A receipt can be allocated across multiple posted invoices for the same customer.
- Partial payments are supported. Posted allocations reduce the invoice's outstanding balance.
- Allocation totals cannot exceed the receipt amount, and a posting-time lock/recheck prevents an invoice from being overpaid by concurrent or later receipts.
- Funds not allocated to invoices are credited to customer deposits and advances (GL account 2500); this supports prepayments without incorrectly reducing AR.
- Posting creates a balanced journal: debit the selected bank GL account, credit accounts receivable for allocations, and credit customer deposits for the unallocated balance.
- Posting also creates an incoming bank transaction linked to the journal so the receipt is available to bank reconciliation.
- Receivables ageing reports show net outstanding invoice balances after posted receipts.
- Supplier payments support drafts, multi-bill allocations, partial bill settlements, maker-checker posting, balanced AP/bank journals, outgoing bank transactions and draft cancellation.
- Customer credit notes support invoice-linked drafts, outstanding-balance controls, independent posting, balanced revenue/AR reversals, cancellation and AR ageing integration. Draft receipts and draft credit notes reserve the same invoice balance.
- Customer deposit refunds support receipt-linked unallocated-balance checks, maker-checker posting, balanced customer-deposit/bank journals, outgoing bank transactions and draft cancellation.
- Sales orders support multi-product draft capture, GST treatment, stock availability checks, approved-order stock reservations, independent approval and fulfilment. Fulfilment issues inventory through the valuation ledger and creates a draft customer invoice with product-level lines.
- POS till sessions support cashier-scoped opening floats, branch/warehouse cash drawers, posted-invoice cash settlement, automatic change calculation, linked customer receipts and bank transactions, manager close/count and expected-versus-counted cash variance.
- Supplier credit notes support posted PGK general expense bills. Supplier inventory credit notes support matched goods bills, return-quantity and on-hand checks, independent posting, FIFO/weighted-average stock issue, GST input-credit reversal, AP reduction and purchase-price variance accounting.
- Domestic PNG GST is posted on general supplier bills, customer invoices and eligible PO-matched goods/landed-cost invoices with company registration settings and supplier registration/tax-invoice evidence for input credits. A G1-style management summary reports sales bases net of output GST.
- Import assessments record actual Customs-assessed duty, excise, customs value and freight/insurance, plus HS code, import declaration, assessment reference and tariff source/verification date. No tariff rate is guessed.
- Accounts payable ageing nets posted supplier payment allocations and posted supplier stock returns; accounts receivable ageing nets posted customer receipts and credit notes.
- Customer credit limits and credit holds are configurable in PGK. Company owners/admins can manage them through the customer credit controls screen. Approval of a sales order and posting of a customer invoice both enforce the policy. Exposure includes posted unpaid invoices and approved unfulfilled sales orders; posted receipt allocations and posted credit notes reduce exposure. An unset credit limit means no numeric limit; a credit hold always blocks new credit commitments.

## Item-level sales returns
- Posted sales-order invoices support draft item-level returns with per-line quantity, condition (resellable/damaged/defective), return reason and receiving warehouse.
- Draft returns reserve invoice-line quantities and gross credit value; cancellation releases those reservations. Posting rechecks remaining quantities and value under locks.
- Resellable goods create a customer-return stock movement using the combined quantity and carrying value of all original sales issue movements for that product/order, supporting split fulfilment. The contributing source movement IDs are retained on each return line. Inventory value is restored and cost of goods sold is credited. Damaged/defective goods are recorded as received but are not added to sellable on-hand stock.
- Posting creates a GST-adjusted customer credit note, reverses revenue and output GST, reduces open AR, and credits customer deposits for any amount exceeding the invoice's remaining receivable. Maker-checker prevents the return creator from posting.
- Current valuation limitation: where a FIFO issue consumed multiple cost layers, a partial return uses the blended carrying cost across the original issue movements; exact per-layer consumption restoration is still outstanding and requires issue-to-layer allocation provenance. Damaged/defective goods are recorded on the return document but are excluded from sellable on-hand and inventory valuation; a dedicated quarantine/non-sellable stock ledger is still required for full physical disposition tracking.

## POS cash refunds and transaction voids
- Cash refunds are linked to a posted item-level sales-return credit note and the original POS cash transaction. The amount is capped by both the unrefunded customer-deposit balance and the remaining value of the original POS cash sale.
- Refund drafts reserve deposit and sale value; the cashier who created the refund cannot post it. Posting debits customer deposits (2500), credits the till cash asset, creates an outgoing bank transaction and reduces expected till cash.
- POS void requests are maker-checker controlled. Posting reverses the original cash receipt settlement (debit AR, credit till cash), marks the receipt reversed and POS transaction voided, reopens the invoice receivable and records an outgoing bank transaction.
- Voids are blocked after subsequent customer receipts, credit notes, sales returns or refunds. A new POS cash transaction can be recorded against the reopened invoice after the void posts.
- A POS void reverses the cash settlement, not the underlying posted invoice; the invoice remains open in AR for later settlement.

## Accounting example
For a K100 customer receipt allocated K80 to posted invoices:
- Debit bank K100.
- Credit accounts receivable K80.
- Credit customer deposits and advances K20.

The K20 remains a customer liability until allocated or refunded through a separately controlled workflow.

## Controls
- Customer, invoice, bank account, receipt and allocations are checked against the active company.
- Branch-restricted users cannot post receipts or allocate funds outside their assigned branch.
- Invoice allocations must belong to the receipt customer and target posted invoices.
- Posting transactions lock source records and recheck current outstanding balances.
- Receipt creator and poster must be different users.
- Customer credit policy is checked during sales-order approval and invoice posting; the customer record is company-scoped and credit administration is restricted to owners/admins.
- Receipt journal and bank transaction are created atomically.
- Posted receipts are not edited in place; corrections require controlled refund/reversal workflows.

## Remaining work before Phase 10 acceptance
- Picking/packing barcode scans and route/delivery-run planning remain outstanding. Dispatch manifests now support multiple partial deliveries per fulfilled order, carrier/vehicle references, dispatch confirmation and POD receiver/reference/notes; POD file uploads and mobile signature capture remain outstanding.
- EFTPOS terminal integration and automated settlement matching.
- Customer statements: company/branch-scoped CSV exports are implemented from the Finance customer list, with invoice debits, posted receipt allocations, posted credit notes, date-range filtering and brought-forward opening balances. PDF output, email delivery, statement history and automated overdue reminders remain outstanding.
- Price lists, customer-specific pricing, discount permissions and approval thresholds.
- Multi-currency invoices/receipts and foreign-exchange gains/losses.
- Complete GST debit/adjustment-note workflow and statutory G1 filing automation.
- Receipt reversals and customer advance reallocation with full audit trail.
- Full automated feature coverage for credit-limit exposure, payment/credit offsets, cross-company isolation and branch rules.

## Acceptance checks
- Apply all migrations to a clean PostgreSQL database and run the complete test suite.
- Verify partial payments reduce net AR ageing and fully settled invoices disappear.
- Verify allocation cannot exceed receipt amount or current invoice outstanding.
- Verify a customer cannot pay another customer's invoice.
- Verify maker-checker prevents the receipt creator from posting.
- Verify unallocated receipt value credits customer deposits (2500).
- Verify receipt posting creates a bank transaction and balanced journal.
- Verify branch and tenant isolation for receipt creation, posting, invoice allocation and reports.
- Verify supplier payments cannot allocate to another supplier/company/branch, cannot over-settle bills, require an independent poster, create a balanced AP/bank journal and reduce AP ageing only after posting.
- Verify item-level sales returns cannot exceed invoice-line quantities, total original fulfilled quantities across split issue movements, or previously uncredited invoice value, including competing drafts; verify resellable return cost and GST/revenue/AR journals.
- Verify POS refunds are limited by both the source credit note's unrefunded deposit and the original POS sale amount, use maker-checker, post a balanced deposit/cash journal and reduce expected till cash.
- Verify POS voids reopen AR, reverse the customer receipt, post a balanced cash/AR journal and outgoing bank transaction, and are blocked by later receipts, credits, returns or refunds.
- Verify till closing expected cash includes cash sales less posted refunds and void cash-outs.
- Verify resellable returns restore stock and inventory value at the original issue movement's weighted unit cost, and credit cost of goods sold.
- Verify damaged/defective returns are recorded but do not increase sellable on-hand stock.
- Verify sales-return posting reverses revenue and output GST, creates a posted credit note, reduces AR and credits customer deposits for any overpayment.
- Verify the return creator cannot post their own return and cancellation releases quantity/value reservations.
- Verify a customer on credit hold cannot approve a sales order or post an invoice.
- Verify approved orders plus unpaid posted invoices cannot exceed the customer credit limit, while posted receipts and credit notes release available credit.
- Verify credit limits and holds cannot be changed by a non-owner/admin or across company boundaries.
- Accountant review is required before production use, especially for customer advance/refund accounting, GST and period-close treatment.

This is an implementation candidate, not a production certification. It must pass CI, migration tests, tenant/branch isolation tests, acceptance review and accountant review before production use.


## Customer overdue reminders
- Customer reminder delivery is opt-in and disabled by default. Finance users can enable it per customer and choose a 1–90 day repeat interval; the finance screen offers 3, 7, 14 and 30 day presets.
- The `anerp:send-overdue-reminders` command calculates overdue posted invoice balances after posted receipt allocations and posted credit notes, then sends one consolidated email per customer.
- A unique company/customer/date log prevents duplicate sends on the same day. Successful sends enforce the configured repeat interval; failed attempts are retained with an error reason and can be retried by rerunning the command.
- Customers without an email address cannot enable reminders. Delivery requires valid outbound mail transport configuration.
- Configure the host scheduler to run `php artisan anerp:send-overdue-reminders` daily. Verify SMTP delivery and failure logs before enabling customers.


## Dispatch manifests and proof of delivery
- A fulfilled sales order can be split across multiple dispatch manifests. Each manifest records selected order-line quantities, carrier, vehicle/waybill reference and dispatch notes.
- Dispatch quantities are checked under a sales-order lock against quantities already allocated to prepared, dispatched and delivered manifests. A line cannot be dispatched beyond the original order quantity.
- Manifests move through prepared → dispatched → delivered. A dispatched manifest requires a named receiver before POD can be recorded; optional docket/POD reference and delivery-condition notes are retained with the user and timestamp.
- Dispatch and POD actions are tenant- and active-branch-scoped and require the sales fulfilment permission.
- Sales-order fulfilment now prepares the draft invoice but does not issue stock. Each prepared manifest requires SKU scans against the product SKU before dispatch; scans are quantity-bounded and retained with user/time audit data. Confirming dispatch checks physical on-hand stock, aggregates duplicate SKUs, creates costed inventory issue movements for the dispatched quantities, and posts the corresponding inventory/COGS journal through the existing inventory ledger. A sales-order invoice cannot be posted until every order line has been fully dispatched across its manifests. Remaining warehouse work includes barcode aliases/GTIN support, bin locations, wave/batch picking, packing verification, handheld camera integration, shipment-specific invoices, POD file/signature capture and carrier integrations.


## Warehouse bin locations, put-away and directed picking

- Warehouse bin masters are company- and warehouse-scoped, with unique warehouse bin codes and company-wide unique scan barcodes. Bins carry zone/aisle/rack/shelf coordinates and a pick, reserve or quarantine type.
- Put-away records an allocation movement against stock already present in the warehouse ledger. It does not create inventory, change valuation, or post a second general-ledger movement. Put-away is rejected when it exceeds unallocated warehouse on-hand; quarantine bins cannot receive sellable put-away.
- Bin quantities are derived from an append-only `stock_bin_movements` ledger. Dispatch scans record the bin barcode and a negative pick movement; the bin must be active, belong to the order warehouse, be a pick/reserve bin, and contain the scanned SKU quantity.
- Warehouses with configured active bins require a bin barcode on each dispatch pick scan. Warehouses without configured bins retain the previous SKU-only scan flow for backward compatibility.
- Dispatch completion records the bin allocation release and posts the existing warehouse stock issue exactly once. The bin balance is not double-decremented by the dispatch completion record.
- The warehouse bin screen provides bin creation, put-away and derived bin balances. The sales dispatch scan form accepts product SKU and bin barcode.
- Automated coverage verifies put-away cannot allocate more than physical unallocated stock, company-wide barcode uniqueness, required bin barcode, invalid-bin rejection, bin stock enforcement, scan audit retention and dispatch reconciliation.

Operational boundaries: inter-bin transfer workflows, directed replenishment/wave picking, cycle-count-by-bin, quarantine release/disposal, GTIN aliases and barcode label/PDF printing remain follow-up work. Existing stock that has not been put away is intentionally not selectable from a configured-bin dispatch workflow until allocated to a pick/reserve bin.


### Inter-bin transfers

- Inventory managers can transfer tracked stock between active bins in the same warehouse using the bin management screen.
- Each transfer writes paired `transfer_out` and `transfer_in` movements in one database transaction. The source balance is locked and validated before either movement is recorded.
- Transfers cannot cross warehouse boundaries; use the existing warehouse stock-transfer workflow for that. Quarantine bins are excluded from ordinary transfers and require a dedicated controlled disposition/release workflow.
- Inter-bin transfers do not change warehouse on-hand, inventory valuation or general-ledger balances. Bin balances are derived from the movement ledger.
- Automated coverage verifies source and destination balances, unchanged warehouse stock and rejection of transfers exceeding the source bin balance.


### Controlled quarantine, release and disposal

- Inventory managers move stock from an active pick/reserve bin into an active quarantine bin in the same warehouse. Paired append-only movements retain the case reference.
- Quarantine intake does not change warehouse on-hand or valuation. Quarantined stock is excluded from normal picking and ordinary inter-bin transfers.
- Release and disposal require the separate inventory adjustment approval permission. The case creator cannot approve their own disposition. Release requires an active non-quarantine destination bin in the same warehouse.
- Disposal posts an inventory adjustment-out through the existing valuation and general-ledger services and records the matching negative quarantine-bin movement. Case reason, resolution notes, creator, approver and timestamp are retained.
- Resolution is locked and status-gated against duplicate posting. Cases cannot be resolved if the quarantine bin no longer holds the full case quantity.


### Bin-level cycle counts

Cycle counts capture expected and physical quantities for one product/bin. Variances remain pending until independently approved by a user with `inventory.adjust.approve`. Approval rechecks the bin snapshot, posts the corresponding inventory adjustment through the costing and GL pipeline, and records an append-only `cycle_count_in` or `cycle_count_out` movement. Repeated approvals are rejected; quarantine bins are excluded.

### Digital proof-of-delivery evidence

- A dispatched manifest can capture a receiver signature image from a mobile device camera or file picker (PNG/JPEG) and attach up to five signed dockets or delivery photographs (PDF/PNG/JPEG).
- Upload limits are enforced server-side: signature image up to 5 MiB; each POD document up to 10 MiB; no more than five documents per manifest.
- Evidence is stored on Laravel's private local disk, never in the public web root. The database retains company/manifest scope, evidence type, original filename, detected MIME type, byte size, uploader and upload timestamp.
- Evidence downloads require the sales-view permission and are scoped to the active company, branch and exact dispatch manifest. Unknown or cross-manifest attachment IDs return not found.
- Text-only receiver/POD references remain supported for backward compatibility. Signature capture is currently an uploaded image (including a camera capture), not a cryptographic digital-signature service or an in-browser drawn-signature pad.
- Production operations must configure private storage backups, retention and malware scanning before accepting untrusted external files at scale.

### Product barcode / GTIN registry and scan-to-pick

- Product catalogue supports one primary barcode plus up to 20 additional identifiers, entered as newline-, comma- or semicolon-separated aliases.
- GTIN-8, UPC-A / GTIN-12, EAN-13 / GTIN-13 and GTIN-14 values are checked using the GS1 check digit algorithm.
- A company-scoped unique registry prevents a barcode from being assigned to multiple products within the same company. Existing product primary barcodes are migrated into the registry.
- Warehouse dispatch picking resolves SKU, primary barcode and registered aliases to the exact product on the manifest; scans for products not on the manifest or already fully picked are rejected.
- The original scan value is retained in the immutable pick-scan history. Existing SKU-based workflows remain supported.



## Warehouse replenishment planning

- Configure minimum, maximum, and reorder-point quantities per product and warehouse.
- Planning distinguishes physical on-hand, approved sales-order reservations, unreserved available stock, outstanding incoming purchase-order quantities, and projected stock.
- Incoming quantities include only submitted, approved, and partially received purchase orders; draft and fully received orders are excluded.
- Suggested order quantity raises projected stock to the configured maximum when it reaches or falls below the reorder point.
- Selected recommendations create a draft PGK purchase order at the product standard cost. The existing submit and independent approval workflow remains mandatory.
- Company and assigned-branch scope is enforced for warehouse selection and all product/supplier references.
