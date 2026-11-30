# How a generation works

This walks through one image generation from the Generate page to the final charge. It goes in the order things happen, from the Vue pages to the Laravel code. Each step lists the methods involved and, under **Why**, the reasoning behind the design.

## Contents

- [Overview](#overview)
- [Step 1: Loading the Generate page](#step-1-loading-the-generate-page)
- [Step 2: The live cost estimate](#step-2-the-live-cost-estimate)
- [Step 3: How the estimate is calculated](#step-3-how-the-estimate-is-calculated)
- [Step 4: Submitting the form](#step-4-submitting-the-form)
- [Step 5: Saving the generation and holding credits](#step-5-saving-the-generation-and-holding-credits)
- [Step 6: Sending it to Pixelforge (queued job)](#step-6-sending-it-to-pixelforge-queued-job)
- [Step 7: Status updates, three ways in](#step-7-status-updates-three-ways-in)
- [Step 8: Applying a status update](#step-8-applying-a-status-update)
- [Step 9: Settling the money](#step-9-settling-the-money)
- [Step 10: The History page updating live](#step-10-the-history-page-updating-live)
- [Where each piece lives](#where-each-piece-lives)

---

## Overview

```
Create.vue ──(POST /generations/estimate, while typing)──▶ EstimateGenerationCostController ──▶ CostCalculator
     │
     └─(POST /generations, on submit)──▶ GenerationController@store
                                            ├─ CostCalculator::estimate()      price the maximum
                                            ├─ Generation::create()            status = pending
                                            ├─ CreditLedger::hold()            reserve the maximum
                                            └─ dispatch SubmitGenerationToPixelforge
                                                         │
                                                         ▼  (queue worker)
                                               PixelforgeClientService::createGeneration()
                                                         │
          ┌──────────────────────────────────────────────┼─────────────────────────────────┐
          ▼                                              ▼                                 ▼
   create response                          webhook POST /webhooks/pixelforge     pixelforge:sync (every minute)
          └──────────────────────────────────────────────┼─────────────────────────────────┘
                                                         ▼
                                    GenerationLifecycleService::applySnapshot()
                                                         │  (final status)
                                                         ▼
                                    CreditLedger::settle()  release the hold, charge the actual cost
                                                         │
Index.vue ◀──(usePoll every 2.5s while anything is active)──┘
```

**Money is never a float.** Every amount is an integer number of **nanodollars** (1 USD = 1,000,000,000), handled by [Nanodollars.php](app/Billing/Nanodollars.php).

> **Why:** Pixelforge reports costs to 9 decimal places (`"0.046125000"`). Floats can't represent those exactly, and the rounding errors add up across many small charges. Integers are exact, and `bcmath` handles the conversion to and from Pixelforge's decimal strings. The browser only _formats_ money ([money.ts](resources/js/lib/money.ts)) and never does arithmetic that matters.

---

## Step 1: Loading the Generate page

**Route:** `GET /generate` → `generations.create` ([web.php:14](routes/web.php:14))

| Layer | Method                                                                                     | What it does                                                                                                                                                               |
| ----- | ------------------------------------------------------------------------------------------ | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| PHP   | `GenerationController::create()` ([:45](app/Http/Controllers/GenerationController.php:45)) | Renders `generations/Create` with `sizes`, `qualities` (from the `GenerationSize` / `GenerationQuality` enums), the 4 most recent generations, and `hasActiveGenerations`. |
| PHP   | `HandleInertiaRequests::share()` ([:38](app/Http/Middleware/HandleInertiaRequests.php:38)) | Shares `auth.user` on every page, which includes `balance_nanos`.                                                                                                          |
| Vue   | [Create.vue](resources/js/pages/generations/Create.vue)                                    | Sets up `useForm` (prompt, size, quality, reference_images) and a separate `useHttp` for the estimate.                                                                     |

> **Why the sizes and qualities come from the server:** the PHP enums are the single source of truth. The validation rules (`Rule::enum(...)`) and the page options come from the same place, so the UI can never offer an option the backend would reject.

---

## Step 2: The live cost estimate

**Route:** `POST /generations/estimate` → `generations.estimate`, throttled to 120/min ([web.php:19](routes/web.php:19))

| Layer | Method                                                                                                             | What it does                                                                                                                       |
| ----- | ------------------------------------------------------------------------------------------------------------------ | ---------------------------------------------------------------------------------------------------------------------------------- |
| Vue   | `refreshEstimate()` ([Create.vue:71](resources/js/pages/generations/Create.vue:71))                                | Copies the form values into the `estimator` and POSTs them. Sends only a _count_ of reference images, not the URLs.                |
| Vue   | `watchDebounced(..., { debounce: 250 })` ([:84](resources/js/pages/generations/Create.vue:84))                     | Re-runs the estimate 250ms after the user stops typing or changes size, quality or image count. It also runs once on mount.        |
| PHP   | `EstimateGenerationCostRequest::rules()` ([file](app/Http/Requests/Generations/EstimateGenerationCostRequest.php)) | Lenient validation: the prompt may be empty.                                                                                       |
| PHP   | `EstimateGenerationCostController::__invoke()` ([file](app/Http/Controllers/EstimateGenerationCostController.php)) | Calls the service and returns the estimate, the user's balance and the markup percent as JSON, or a 503 if pricing is unavailable. |
| PHP   | `EstimateGenerationCostService::getEstimate()` ([file](app/Services/Pixelforge/EstimateGenerationCostService.php)) | Fetches pricing and runs `CostCalculator::estimate()`. Returns `false` if Pixelforge can't be reached.                             |
| PHP   | `PixelforgeClientService::pricing()` ([:78](app/Services/Pixelforge/PixelforgeClientService.php:78))               | `GET /v1/pricing`, **cached for 10 minutes**, returned as a `PricingService` value object.                                         |
| Vue   | template ([:257](resources/js/pages/generations/Create.vue:257))                                                   | Shows `min – max`, a token breakdown, the balance, and a "Buy credits" warning if `balance < max_charge_nanos`.                    |

> **Why `useHttp` instead of an Inertia visit:** the estimate is plain JSON, not a page. `useHttp` (new in Inertia v3) gives the same `processing` / `hasErrors` / `response` state as `useForm` without touching the URL or page props.
>
> **Why debounce at 250ms and throttle at 120/min:** the prompt changes on every keystroke. Debouncing keeps it to roughly one request per pause in typing, and the server throttle is a backstop against a runaway client.
>
> **Why the pricing is cached:** every estimate needs Pixelforge's rates, and rates rarely change. Without the cache, each keystroke pause would make a round trip to Pixelforge. Ten minutes keeps prices fresh enough while cutting nearly all of those calls.
>
> **Why the estimate is a range:** Pixelforge only knows the exact token counts once the image is done (see Step 3). Showing min–max is honest about that, and the max is exactly what will be reserved on submit.
>
> **Why a pricing outage returns 503 rather than an error page:** the page stays usable and shows "Estimate unavailable" in place of the number.

---

## Step 3: How the estimate is calculated

**`CostCalculator::estimate()`** ([CostCalculator.php:46](app/Billing/CostCalculator.php:46)), using the constants from `/v1/pricing` held in [PricingService.php](app/Services/Pixelforge/PricingService.php):

| Token type  | How it's estimated                                                                    | Varies?                           |
| ----------- | ------------------------------------------------------------------------------------- | --------------------------------- |
| Input text  | `ceil(prompt length ÷ characters_per_text_token)`, then ± `text_token_variance` (15%) | A little                          |
| Input image | `reference image count × per_reference_image` (765)                                   | No                                |
| Output      | `outputTokensFor(quality, size)`, a fixed table                                       | No                                |
| Reasoning   | `reasoningRangeFor(quality)` → `{min, max}`                                           | **A lot** (e.g. medium 200–2,000) |

The minimum cost uses the low end of every range and the maximum uses the high end. Each cost is then:

1. **`providerCost()`** ([:27](app/Billing/CostCalculator.php:27)): `Σ(tokens × rate) ÷ 1,000,000`, rounded up once. Rates are "nanodollars per 1M tokens".
2. **`chargeFor()`** ([:41](app/Billing/CostCalculator.php:41)): `provider cost × 125 ÷ 100`, rounded up. The markup comes from `config('billing.markup_percent')`.

> **Why sum first and divide once:** dividing each token type separately would round four times. Summing the numerators means there's a single rounding step of less than one nanodollar.
>
> **Why always round up (`Nanodollars::divideRoundUp`):** if rounding has to go one way, it goes in the business's favour by at most one nanodollar. That's far below anything a user could notice, and it means we never sell below cost.
>
> **Why "reasoning" tokens:** that's Pixelforge's own name for the model's hidden planning before it draws. They're billed, not visible, and the biggest source of uncertainty in the price.
>
> **Why one calculator for both the estimate and the hold:** the number the user sees on the page is exactly the number that gets reserved on submit.

---

## Step 4: Submitting the form

| Layer | Method                                                                                            | What it does                                                                                                                                                       |
| ----- | ------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Vue   | `canSubmit` ([Create.vue:107](resources/js/pages/generations/Create.vue:107))                     | Disables the button unless the prompt is non-empty, ≤ 4,000 characters, the user can afford the max, and nothing is already submitting.                            |
| Vue   | `submit()` ([:126](resources/js/pages/generations/Create.vue:126))                                | Strips blank reference-image rows with `form.transform()` and POSTs to `generations.store`. Resets the prompt and images on success. Also bound to ⌘/Ctrl + Enter. |
| Vue   | `ReferenceImageInputs.vue` ([file](resources/js/components/generations/ReferenceImageInputs.vue)) | Up to 4 URL inputs, bound with `v-model`.                                                                                                                          |

**Route:** `POST /generations` → `generations.store`, throttled to 20/min ([web.php:15](routes/web.php:15))

| Layer | Method                                                                                               | What it does                                                                                          |
| ----- | ---------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------- |
| PHP   | `StoreGenerationRequest::rules()` ([file](app/Http/Requests/Generations/StoreGenerationRequest.php)) | Prompt required ≤ 4,000; size/quality must be valid enum values; ≤ 4 distinct http(s) reference URLs. |
| PHP   | `size()`, `quality()`, `referenceImages()`                                                           | Typed accessors so the controller gets enums and a clean list, not raw input.                         |

> **Why validate the same limits on both sides:** the browser checks give instant feedback; the server checks are the ones that count. The server rules mirror Pixelforge's own limits, so a bad request fails here with a clear message instead of failing later inside a background job.
>
> **Why the affordability check is repeated on the server:** the balance shown in the browser can be stale (another tab, another generation). The real check happens under a database lock in Step 5.

---

## Step 5: Saving the generation and holding credits

**`GenerationController::store()`** ([GenerationController.php:60](app/Http/Controllers/GenerationController.php:60))

1. **Get pricing** with `$pixelforge->pricing()`. If Pixelforge can't be reached, the request fails with a validation error on `prompt`: "We couldn't reach Pixelforge to price this generation…"
2. **Re-calculate the estimate** with `CostCalculator::estimate()` on the server.
3. **In one DB transaction:**
    - Create the `Generation` with a new **UUID**, `status = pending`, and the estimated min/max charges.
    - **`CreditLedger::hold($generation, maxChargeNanos)`** ([CreditLedger.php:45](app/Billing/CreditLedger.php:45)):
        - locks the user row (`lockForUpdate`)
        - throws `InsufficientCreditsException` if the balance is below the max
        - otherwise writes a `hold` transaction for `-max` and lowers the balance
4. If credits are short, the exception becomes a validation error on `balance`, which Create.vue shows under the button.
5. **Dispatch `SubmitGenerationToPixelforge`**, flash a success toast, and redirect to History.

> **Why hold the _maximum_:** the real cost isn't known until Pixelforge finishes. Holding the most it could cost means a user can never end up with a negative balance, even with several generations running at once. The unused part is released in Step 9.
>
> **Why the user row is locked:** two submits at the same moment could otherwise both read "balance $1.00" and both succeed. With the lock, the second one waits for the first and then sees the lower balance.
>
> **Why the generation and the hold share a transaction:** you can never have a generation with no hold, or a hold with no generation. If either step fails, both roll back.
>
> **Why Pixelforge is called from a queued job and not here:** Pixelforge can be slow, busy or rate-limited. Calling it here would leave the user's browser waiting on it and make retries awkward. The request only does fast local work and returns immediately.
>
> **Why the app generates its own UUID:** it's known before Pixelforge is ever contacted. Step 6 uses it as the idempotency key, and Step 7 uses it to match webhooks.

---

## Step 6: Sending it to Pixelforge (queued job)

**`SubmitGenerationToPixelforge::handle()`** ([SubmitGenerationToPixelforge.php:47](app/Jobs/SubmitGenerationToPixelforge.php:47)), run by the queue worker.

1. Reload the generation; **exit if it's no longer `pending`** (already handled).
2. Increment `submission_attempts`.
3. **`PixelforgeClientService::createGeneration()`** ([:33](app/Services/Pixelforge/PixelforgeClientService.php:33)) → `POST /v1/generations` with:
    - header `Idempotency-Key: {uuid}`
    - body `metadata.generation_uuid = {uuid}`
4. On success: set `submitted_at` and pass the response to `GenerationLifecycleService::applySnapshot()` (Step 8). It usually comes back as `queued`.

**When something goes wrong** (`handleApiError()` [:96](app/Jobs/SubmitGenerationToPixelforge.php:96), `retryOrGiveUp()` [:124](app/Jobs/SubmitGenerationToPixelforge.php:124)):

| Error                                                                                                       | What happens                                                                                                                                                                 |
| ----------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `concurrency_limit_exceeded`                                                                                | Shows "Waiting for a free slot…" and releases the job back to the queue after `Retry-After` (or 5s). Keeps trying for up to **15 minutes**, then fails.                      |
| Retryable (`overloaded`, `rate_limit_exceeded`, 5xx) or network failure                                     | Shows "Pixelforge is busy, retrying…". Retries with exponential backoff (2, 4, 8… seconds, or `Retry-After` if longer), up to **6 attempts**, then fails.                    |
| Anything else (`content_policy_violation`, `validation_failed`, `daily_limit_exceeded`, `invalid_api_key`…) | Fails straight away with a user-friendly message from `messageFor()` ([:138](app/Jobs/SubmitGenerationToPixelforge.php:138)). An invalid API key is also logged as critical. |
| The job crashes unexpectedly                                                                                | `failed()` ([:82](app/Jobs/SubmitGenerationToPixelforge.php:82)) fails the generation as a last resort.                                                                      |

Every failure path goes through **`GenerationLifecycleService::failBeforeSubmission()`** ([:78](app/Services/GenerationLifecycleService.php:78)), which marks it `failed` and settles. That releases the hold, so **the user isn't charged**.

> **Why the UUID is the `Idempotency-Key`:** if a request times out, we can't tell whether Pixelforge received it. Retrying with the same key means Pixelforge returns the original generation instead of creating (and billing) a second one.
>
> **Why the UUID is also sent as `metadata`:** Pixelforge's webhook can arrive _before_ the create response does, when we don't yet know Pixelforge's own id. The metadata lets the webhook find the row anyway.
>
> **Why `ShouldBeUnique` on the UUID:** it stops the same generation being queued twice at once.
>
> **Why the concurrency limit is treated differently from other errors:** "account is full" isn't a fault; it clears as soon as another generation finishes. So it waits on a clock (15 minutes) instead of counting against the 6-attempt limit.
>
> **Why `release()` rather than throwing:** releasing puts the job back on the queue with a delay of our choosing (backoff or `Retry-After`). The job decides for itself whether to retry, based on the error type and its own `submission_attempts` column, instead of leaving that to the queue's retry settings. `retryUntil()` (20 minutes) is only the outer limit.
>
> **Why `failed()` exists:** whatever goes wrong, credits must never stay held. It's the safety net for bugs we didn't anticipate.

---

## Step 7: Status updates, three ways in

Pixelforge's status changes (`queued → processing → succeeded/failed`) can reach the app by three routes. All three hand a Pixelforge generation object (a "snapshot") to the same method, `applySnapshot()`.

### a) The create response

Already covered in Step 6: the response to `POST /v1/generations` is itself a snapshot.

### b) Webhooks (the main route)

**Route:** `POST /webhooks/pixelforge` ([webhooks.php](routes/webhooks.php)), registered in [bootstrap/app.php:18](bootstrap/app.php:18) outside the `web` group and throttled to 600/min.

**`PixelforgeWebhookController::__invoke()`** ([file](app/Http/Controllers/Webhooks/PixelforgeWebhookController.php)):

1. **Verify the signature:** `WebhookSignatureService::isValid()` ([file](app/Services/Pixelforge/WebhookSignatureService.php)) checks the `Pixelforge-Signature` header (`t=<unix>,v1=<hmac>`). The HMAC-SHA256 is over `"{t}.{raw body}"`, the timestamp must be within 5 minutes, and the comparison uses `hash_equals`. A bad signature gets a 400.
2. Reject malformed JSON with a 400; acknowledge `ping` events.
3. **In one transaction:**
    - Record the event with `WebhookEvent::createOrFirst(['event_id' => ...])`. If it already existed, stop and return `duplicate`.
    - Find the generation (`findGeneration()`): by `metadata.generation_uuid` first, then by `pixelforge_id`.
    - Call `applySnapshot()`.
4. Return `200 {received: true, outcome}`.

> **Why outside the `web` group:** Pixelforge has no session cookie or CSRF token. It proves who it is with the signature instead.
>
> **Why verify against the raw body:** re-encoding parsed JSON can change whitespace or key order, which would change the HMAC. The signature has to be checked on the exact bytes that were signed.
>
> **Why a timestamp tolerance:** without it, someone who captured one valid webhook could replay it forever. Five minutes allows for clock drift while closing that window.
>
> **Why `hash_equals`:** a normal string comparison stops at the first wrong character. Its timing could leak how much of a forged signature was correct.
>
> **Why store each event id (unique index):** Pixelforge delivers _at least once_, so the same event can arrive twice. The unique `event_id` makes the second delivery a no-op, even when both arrive at the same moment.
>
> **Why recording the event and applying it share a transaction:** if the app crashes halfway, both roll back. Pixelforge then retries, and the event is processed from scratch rather than being marked "seen" without ever being applied.
>
> **Why an unknown generation still gets a 200:** retrying won't make an unknown generation appear, so returning an error would only make Pixelforge keep retrying. It's logged as a warning instead.

### c) Polling fallback

**`pixelforge:sync`** ([SyncActiveGenerations.php](app/Console/Commands/SyncActiveGenerations.php)), scheduled **every minute** with `withoutOverlapping()` ([console.php](routes/console.php)).

- Finds up to 20 `queued`/`processing` generations that have a `pixelforge_id` and haven't changed for 60 seconds.
- For each one, calls `PixelforgeClientService::getGeneration()` → `GET /v1/generations/{id}` and passes the result to `applySnapshot()`.
- Stops early if Pixelforge rate-limits it.

> **Why polling as well as webhooks:** webhooks can be lost (an outage on our side, a misconfigured URL, Pixelforge giving up). Polling generations that have gone quiet means nothing stays stuck in "processing" forever, while keeping API calls low because healthy generations are updated by their webhooks first.

---

## Step 8: Applying a status update

**`GenerationLifecycleService::applySnapshot()`** ([GenerationLifecycleService.php:34](app/Services/GenerationLifecycleService.php:34)) is the one place a generation's status changes.

1. Lock the generation row (`lockForUpdate`).
2. Save `pixelforge_id` if we didn't have it yet, and set `last_synced_at`.
3. **Check whether the move is allowed** with `GenerationStatus::canTransitionTo()` ([GenerationStatus.php:36](app/Enums/GenerationStatus.php:36)):
    - ranks: `pending 0 → queued 1 → processing 2 → succeeded/failed 3`
    - a move is allowed only if it goes **forward** and the current status isn't final
    - if it isn't allowed, nothing changes except `last_synced_at`
4. Update the status and timestamps.
5. On **succeeded**, `recordSuccess()` ([:104](app/Services/GenerationLifecycleService.php:104)):
    - stores `usage` and `rates` from the snapshot
    - `provider_cost_nanos = CostCalculator::providerCost(usage, rates)`
    - `charged_nanos = CostCalculator::chargeFor(provider cost)`
    - stores the `image_url` and when it expires
6. On **failed**, stores `error.code` and `error.message`.
7. If the new status is final, call **`CreditLedger::settle()`** (Step 9).

> **Why status only moves forward:** webhooks arrive out of order. A late `processing` event that turns up after `succeeded` must not undo it. Ranking the statuses and refusing to move backwards makes stale events harmless.
>
> **Why lock the row:** a webhook and the polling job can deliver the same final status at the same moment. The lock makes them take turns, so the second one sees the generation is already final and does nothing.
>
> **Why the cost uses the snapshot's `rates`, not today's `/v1/pricing`:** Pixelforge fixes the rates when a generation is created. If prices changed while it was running, using the snapshot's rates still matches what Pixelforge will bill. This is what makes the admin usage report reconcile exactly.
>
> **Why one method for all three sources:** the rules (only forward, bill once) live in a single place, so they can't drift apart between the webhook, the job and the poller.

---

## Step 9: Settling the money

**`CreditLedger::settle()`** ([CreditLedger.php:61](app/Billing/CreditLedger.php:61)). It's safe to call any number of times.

Under a lock on the user row:

1. If there's a `hold` and no `hold_release` yet, write a **`hold_release`** for `+max`, giving the reservation back.
2. If the generation **succeeded**, has `charged_nanos` and has no `charge` yet, write a **`charge`** for `-actual cost`.

Example (illustrative amounts): hold `-$0.0750`, release `+$0.0750`, charge `-$0.0577`. Net effect: the user paid exactly the actual cost plus 25%. A **failed** generation ends with only the hold and its release, so it was free.

> **Why an append-only ledger instead of just editing the balance:** every change to the balance is a row with its amount and the resulting `balance_after_nanos`. You can always explain how a balance got to its current value, and audit or reconcile it against Pixelforge.
>
> **Why release and charge as separate rows, rather than one "difference" adjustment:** each row means one thing (reserved, unreserved, paid). That makes the history readable and the reconciliation simple: `charge` rows are exactly what the user paid.
>
> **Why a unique `(generation_id, type)` index** ([migration](database/migrations/2026_11_20_210259_create_credit_transactions_table.php)): even if two settles race past the in-code `has()` checks, the database refuses a second `hold`, `hold_release` or `charge` for the same generation. Double charging is impossible at the database level, not just in code.
>
> **Why "safe to call any number of times" matters:** webhooks, polling and the job's failure handler can all reach `settle()`. Making it idempotent means none of them need to know whether one of the others already ran.

---

## Step 10: The History page updating live

After submit, the browser is redirected to `GET /generations` → **`GenerationController::index()`** ([:31](app/Http/Controllers/GenerationController.php:31)): 12 per page, newest first, each passed through **`GenerationResource`** ([file](app/Http/Resources/GenerationResource.php)), plus `hasActiveGenerations`.

| Layer | Method                                                                                         | What it does                                                                                                                                                                     |
| ----- | ---------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Vue   | `initializeFlashToast()` ([flashToast.ts](resources/js/lib/flashToast.ts))                     | Shows the "Generation started" toast flashed in Step 5.                                                                                                                          |
| Vue   | `usePoll(2500, { only: [...] })` ([Index.vue:22](resources/js/pages/generations/Index.vue:22)) | Every 2.5s, reloads only `generations`, `hasActiveGenerations` and `auth`.                                                                                                       |
| Vue   | `watch(hasActiveGenerations)` ([:28](resources/js/pages/generations/Index.vue:28))             | Starts polling when something is in flight and **stops when nothing is**.                                                                                                        |
| Vue   | `GenerationCard.vue` ([file](resources/js/components/generations/GenerationCard.vue))          | Shows the status badge, a message for each in-flight state (or `status_detail`, e.g. "Waiting for a free slot…"), the image (or "expired"), and the estimated vs charged amount. |

The Generate page polls the same way (every 3s) for its "Recent" strip.

> **Why polling the page instead of WebSockets:** polling needs no extra infrastructure (no Reverb, Pusher or Redis pub/sub), and it only runs while something is active. Generations take 5–30 seconds, so a 2.5s refresh feels live enough. The `only:` option keeps each refresh small.
>
> **Why `auth` is in the `only:` list:** the balance in the shared `auth.user` changes when a generation settles. Reloading it means the balance shown updates the moment the charge lands.
>
> **Why the resource uses `uuid` as `id`:** auto-increment ids would reveal how many generations exist and make them guessable. The public id is the UUID.
>
> **Why `image_url_expires_at` is shown:** Pixelforge's image URLs are temporary. The card shows that the link has expired instead of a broken image.

---

## Where each piece lives

| Concern                  | File                                                                                                                                                                                                               |
| ------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Generate page            | [resources/js/pages/generations/Create.vue](resources/js/pages/generations/Create.vue)                                                                                                                             |
| History page             | [resources/js/pages/generations/Index.vue](resources/js/pages/generations/Index.vue)                                                                                                                               |
| Generation card          | [resources/js/components/generations/GenerationCard.vue](resources/js/components/generations/GenerationCard.vue)                                                                                                   |
| Money formatting         | [resources/js/lib/money.ts](resources/js/lib/money.ts)                                                                                                                                                             |
| Routes                   | [routes/web.php](routes/web.php), [routes/webhooks.php](routes/webhooks.php), [routes/console.php](routes/console.php)                                                                                             |
| Page + submit controller | [app/Http/Controllers/GenerationController.php](app/Http/Controllers/GenerationController.php)                                                                                                                     |
| Estimate endpoint        | [app/Http/Controllers/EstimateGenerationCostController.php](app/Http/Controllers/EstimateGenerationCostController.php)                                                                                             |
| Validation               | [app/Http/Requests/Generations/](app/Http/Requests/Generations/)                                                                                                                                                   |
| Pricing maths            | [app/Billing/CostCalculator.php](app/Billing/CostCalculator.php), [app/Billing/CostEstimate.php](app/Billing/CostEstimate.php), [app/Billing/Nanodollars.php](app/Billing/Nanodollars.php)                         |
| Credits                  | [app/Billing/CreditLedger.php](app/Billing/CreditLedger.php)                                                                                                                                                       |
| Pixelforge API           | [app/Services/Pixelforge/PixelforgeClientService.php](app/Services/Pixelforge/PixelforgeClientService.php), [PricingService.php](app/Services/Pixelforge/PricingService.php)                                       |
| Submission job           | [app/Jobs/SubmitGenerationToPixelforge.php](app/Jobs/SubmitGenerationToPixelforge.php)                                                                                                                             |
| Status changes           | [app/Services/GenerationLifecycleService.php](app/Services/GenerationLifecycleService.php), [app/Enums/GenerationStatus.php](app/Enums/GenerationStatus.php)                                                       |
| Webhooks                 | [app/Http/Controllers/Webhooks/PixelforgeWebhookController.php](app/Http/Controllers/Webhooks/PixelforgeWebhookController.php), [WebhookSignatureService.php](app/Services/Pixelforge/WebhookSignatureService.php) |
| Polling fallback         | [app/Console/Commands/SyncActiveGenerations.php](app/Console/Commands/SyncActiveGenerations.php)                                                                                                                   |
