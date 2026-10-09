# Commerce adopts ADR-0015 — design

Date: 2026-10-07 · Target release 0.23.0, step 1 of 3 (then cart always on, then coupons — `2026-10-07-coupons-design.md` §2) · Module: Commerce · Standard: Part D of `2026-10-05-release-0-21-0-design.md` (D1 "what converted means", D2 participant operations, D4 merge listeners), unchanged

## 1. Goal

Commerce is the last large module whose authorization lives in controllers: 30 `Gate::authorize` calls, 43 plain Actions called with `->handle()`, no Queries but one. After this step every Commerce write is an authorising Action, every read a controller makes is a Query, every system path dispatches as a named system actor, and an architecture test keeps it that way. Coupons (step 3) are then born into the pattern.

Behaviour stays the same — routes, responses, mails, events, permissions — except for the deliberate changes in §5.

## 2. What "converted" means here (Part D1/D2, applied)

- Every class in `src/Actions` (excluding `Actions/Concerns`) implements `AuthorizingAction`, plus `AuthorizesRows` when its subject is a row. It is reached through `ActionDispatcher::dispatch()` or **from another Action** — Actions that only ever run inside another Action (§3.4) keep being called with `->handle()` by their caller and declare the capability of the operation they belong to.
- Jobs, listeners, commands, webhooks and settlement adapters dispatch as `Actor::system('commerce:<what>')`.
- Every console, buyer and public read a controller makes is a `Query` run through `$dispatcher->query()`; UI affordances (`can.*` props) come from `$dispatcher->can()`.
- Controllers never call `Gate::`, `->authorize(`, `->handle(`, and never name a Commerce model.
- Buyer operations (cart, checkout, pay, my orders, my documents) are participant operations (D2): capability `Capability::Authenticated`, the ownership rule (`payer_user_id`) in `authorize()` or in the Query's `for()`, and a refusal answers **404**, exactly as `abortUnlessPayer()` does today (#185).
- Brand isolation: console Actions use the `ChecksConsoleBrand` shape the converted modules use (system passes; otherwise console scope allows the brand); the dispatcher's brand guard turns a foreign row into a 404.

## 3. Inventory and target, by area

### 3.1 Console (admin) — dispatch as the signed-in user

| Controller | Actions it dispatches | Queries it reads through |
|---|---|---|
| `OrderAdminController` | `BookManualPayment`, `AddBillingAddressToOrder`, `CancelOrderForUnpaidReversal`, `RefundOrder` | `OrdersQuery` (index, brand filter), `OrderQuery` (show with payments, invoices, credit notes, reversals) |
| `ProductAdminController` | `SaveProduct`, `DeleteProduct` | `ProductsQuery` |
| `SettlementAccountAdminController` | `ConnectSettlementAccount`, `DisconnectSettlementAccount`, `UpdateSettlementAccountDetails`, `UpdateSettlementAccountLabel`, **new** `SaveStripeSettings`, **new** `DeleteStripeSettings` (today direct writes at :220/:260) | `SettlementAccountsQuery`, `StripeSettingsQuery` |
| `CommerceBrandSettingsAdminController` | `UpdateCommerceBrandSettings` | `CommerceBrandSettingsQuery` |
| `WaitingRoomSettingsAdminController` | `UpdateWaitingRoomSettings` | `WaitingRoomSettingsQuery` |
| `BookkeepingExportController` | **new** `SaveBookkeepingSettings` (today a direct write at :68) | `BookkeepingJournalQuery` (operator-wide, as today) |
| `InvoiceDocumentController`, `CreditNoteDocumentController` | — | `InvoicesQuery`, `CreditNotesQuery` |

Capabilities stay as today except §5.2.

### 3.2 Buyer and public — participant operations

| Surface | Actions | Queries |
|---|---|---|
| `CartController` | `OpenCart` (becomes an instance Action), `AddProductToCart`, `ChangeCartLineQuantity`, `RemoveCartLine`, `RestoreCartLine`, `PlaceOrderFromCart` | `MyCartQuery` (replaces the private finders :619-663) |
| `CheckoutController` (`/pay/*`) | **new** `StartOrderPayment` (the controller's former `beginSettlement()`, which writes `Payment` rows); `StartDeferredSettlement` reached through the two deferred adapters, which dispatch it as the running actor (`ActorContext`, fallback `commerce:deferred-start`) | `MyOrderQuery` (replaces `abortUnlessPayer()`), cart handoff through `MyCartQuery` |
| `MyOrdersController`, `MyCreditNoteDocumentController`, `MyInvoiceDocumentController` | — | `MyOrdersQuery`, `MyCreditNotesQuery`, `MyInvoicesQuery` — all payer-scoped |
| `ShopController` (no account) | — | `PublishedProductsQuery`, dispatched as `Actor::system('commerce:public')` like Gallery's and Agenda's public reads |

### 3.3 System paths — named system actors

| Entry point | Actor | Actions |
|---|---|---|
| `StripeWebhookController`, `MollieWebhookController`, `UnzerWebhookController` | `commerce:webhook-stripe` / `-mollie` / `-unzer` | `RecordPaymentSuccess`, `RecordPaymentFailure`, `RecordPaymentReversal`; **new** `RecordProviderTransactionId` (today direct writes at Stripe :170, Unzer :154; also used by `ReconcilePayments` :394/:663) |
| `ReconcilePayments` | `commerce:reconcile` | as above |
| `ExpireCartsCommand`, `ExpireRegistrationOrdersCommand` | `commerce:expire-carts`, `commerce:expire-registration-orders` | `ExpireCarts`, `ExpireRegistrationOrders` |
| `RunDunningSweep` | `commerce:dunning` | `RaiseDunningLevel` |
| `CancelUnpaidReversals` | `commerce:cancel-unpaid-reversals` | `CancelOrderForUnpaidReversal`; its direct invoice write (:201) becomes the new Action `HandUnpaidReversalToDunning` (`RunDunning`) — cancelling and handing to dunning are opposite outcomes, and the cancel Action is also the operator's manual button |
| `ProbeInvoiceNumbering` | `commerce:probe-invoice-numbering` | `DrawInvoiceNumber` |
| `CreateOrderOnSettlementRequested` | `commerce:settlement-requested` | `PlaceOrderFromSettlementRequest`, `PlaceRegistrationLineInCart` |
| `IssueInvoiceOnOrderPaid` | `commerce:order-paid` | `IssueInvoice`, `MarkInvoicePaid` |
| `ConfirmDeferredSettlementOnOrderSettlementDeferred` | `commerce:settlement-deferred` | `IssueInvoiceAtPlacement`, `SendSettlementInstructions` |
| `RefundUnitsOnRegistrationQuantityReduced` | `commerce:quantity-reduced` | `RefundOrder` |
| `ProjectCheckInOnAdmissionCheckedIn` | — (projection, D1) | `ProjectCheckedInAdmission` moves out of `src/Actions` into the listener's own projection write, like `UnprojectCheckInOnAdmissionCheckInCancelled` |
| `GenerateInvoiceDocument`, `GenerateCreditNoteDocument` | `commerce:documents` | `SendInvoiceMail`, `SendCreditNoteMail`; the jobs' own `document_*` column writes stay (they record the job's own output) |
| `RelayRefundEvents` | `commerce:refund-relay` | none — it only re-dispatches already-recorded events, so it runs inside `ActorContext::runAs()` under that name |
| `SettlesDeferredPaymentByBooking`, `BankTransferSettlementAdapter`, `OnSiteSettlementAdapter` | the running actor (`ActorContext::current()`: the console user booking, or the buyer starting a deferred settlement), falling back to `commerce:deferred-booking` / `commerce:deferred-start` when nothing runs | `RecordPaymentSuccess`, `StartDeferredSettlement` |

`ImportOrder` (token API) is already converted.

### 3.4 Actions that run only inside other Actions

`IssueCreditNote`, `RecordRefund`, `RecordOwnRefund`, `DrawInvoiceNumber` (besides the probe), `DrawCreditNoteNumber`, `IssueInvoice` (besides its listener), `ResolveRemovedCartLines`. They implement `AuthorizingAction` with the capability of the operation they serve (`IssueCreditNotes`, `IssueRefunds`, `IssueInvoices`, …) so a future direct dispatch is gated, and their callers keep calling `->handle()`. `ResolveCreditNoteLines` writes nothing and moves out of `src/Actions` to `src/Refunds/ResolveCreditNoteLines.php` (a calculator, not an operation). `SendInvoiceMail`, `SendCreditNoteMail`, `SendSettlementInstructions` are mail-only Actions and implement `AuthorizingAction` like the rest.

### 3.5 Unchanged by design

- Read-model projection listeners and `MoveCommerceDataOnAccountsMerged` write their own tables directly (D1, D4).
- The waiting room's ticket store (Redis/array, `IssueWaitingRoomTicket`, `AdmitFromWaitingRoom`, `WaitingRoomTick`) is not database state and stays outside the pattern; `CommerceWaitingRoomGate`'s staff bypass becomes `Actor::can(Permission::ManageProducts)` through the dispatcher's actor instead of `Gate::forUser()`.
- Metrics listeners.
- Tests in other modules that call Commerce Actions with `->handle()` (the architecture test pins `src/`, not tests).

## 4. The architecture test

`app-modules/commerce/tests/AuthorizationArchitectureTest.php`, a copy of Sponsoring's/GameOps':

1. every file in `src/Actions` and its subfolders except `Concerns/` declares `implements … AuthorizingAction`;
2. no file in `src/Http/Controllers` (including `Api/` webhooks) contains `Gate::`, `->authorize(`, `->handle(` or `<Model>::` for any class in `src/Models`;
3. every file in `src/Queries` implements `Query`.

Plus `CommerceAuthorizationTest.php`: per Action one denial (audited `authorization.denied`) and one allow; per buyer Query a foreign-payer 404.

## 5. Deliberate behaviour changes

### 5.1 Buyer invoice PDFs are payer-scoped

`MyInvoiceDocumentController` today checks only `auth` + `signed:relative`: a forwarded signed link opens the invoice for any signed-in person on the brand. It now reads through `MyInvoicesQuery` (payer-scoped, like the credit-note download beside it): anyone but the payer gets a 404. The signature stays.

### 5.2 Permission clean-up

| Surface | Today | After |
|---|---|---|
| Brand commerce settings (`reversal_repayment_days`) | `commerce.manage-settlement-account` (operator-only) | **new** `commerce.manage-brand-settings` — brand-scoped, holdable by brand roles; migration grants it to every role holding `manage-settlement-account` |
| Waiting-room settings | `commerce.manage-products` | **new** `commerce.manage-waiting-room`; migration grants it to every role holding `manage-products`; added to the `commerce.shop-manager` default role |
| Credit-note PDFs (console) | `commerce.view-orders` | `commerce.view-invoices`, the capability invoice PDFs already use. No grant: the Shop Manager default role (view-orders, no view-invoices) loses credit-note PDFs, which is what ADR-0045 intends ("without invoicing, refunds, …") |

Grant migrations follow `platform/database/migrations/2026_10_03_110000_grant_moderate_interactions.php` (create the permission if missing, `insertOrIgnore` the role grants, forget the permission cache). Permission names carry no translated labels (the role editor shows the raw name), so the catalog is unchanged.

### 5.3 `ManageVouchers` is renamed

`commerce.manage-vouchers` (unused) becomes `commerce.manage-coupons` now, so step 3 finds the right name; a migration renames the row if it exists.

### 5.4 Brand isolation where the finders lacked it

The old console finders looked rows up with `withoutBrandScope()->findOrFail()` and relied on the console's implicit scoping; the Queries now narrow to `ConsoleScope` explicitly. For a single-operator instance nothing changes. With several operators, a person can no longer reach another operator's order, product or settlement account by its ULID (404), and a `?brand=` filter outside the scope shows an empty list. `disconnect` and `updateLabel` on settlement accounts had no scope check at all and now answer 404 for a foreign account.

## 6. Order of work

One task per area, each green on its own and pushed per slice:

1. Console: Queries for console reads + the three new console Actions (§3.1); controllers switch over.
2. Buyer and public surfaces (§3.2) including §5.1.
3. System paths (§3.3) and inner Actions (§3.4).
4. Permission clean-up and rename (§5.2, §5.3) with migrations.
5. Architecture test and `CommerceAuthorizationTest` (§4); `commerce/SPEC.md` gets the short ADR-0015 note the converted modules carry; the Part D order issue ticks Commerce off.

The existing Commerce suite (≈300 tests) is the regression net throughout.

## 7. Out of scope

Retiring `commerce:shop` (step 2), coupons (step 3), the waiting-room store, and converting other modules.
