# Report Notes — Ch7 Testing, Traceability, Bug Fixes & Contribution (for later review)

Draft notes from the 2026-08-10 testing/report-structuring session. Not final report text — review and adapt to your own voice before pasting into the actual chapters.

---

## 1. Functional Requirements Traceability Matrix

| FR ID | Requirement (short) | Test Case# | Test Case Name | Status |
|---|---|---|---|---|
| FR1.1 | Guest browse products, no account | FT-01 | Guest Product Browsing | Drafted |
| FR1.2 | Guest blocked from cart page | FT-02 | Guest Page Access Restriction | Drafted |
| FR1.3 | Guest registration | FT-03 | Guest Registration | Drafted (has 3 scenarios: new email / existing email / password mismatch) |
| FR2.1 | Consumer login/logout | FT-05 | Consumer Login and Logout | Drafted |
| FR2.2 | Manage shopping cart | FT-?? | Manage Shopping Cart | Drafted (was TC16 — renumber to FT scheme) |
| FR2.3 | Place orders | FT-06 | Place Order via Checkout | Drafted (2 scenarios: blocked+resumed / happy path) |
| FR2.4 | View order history | FT-?? | View Order History | Drafted (was TC18 — renumber to FT scheme) |
| FR2.5 | AI product enquiries | Level 2 test | e.g. "Is cornstarch cup safe for hot drinks?" | Placeholder — needs card |
| FR2.6 | AI personalized recommendations | Level 3 test | e.g. "Recommend cups" | Placeholder — needs card |
| FR3.1 | Admin login/logout | FT-?? | Admin Login and Logout | Drafted (was TC19) |
| FR3.2 | Manage product listings | FT-?? | Admin Manage Product Listings | Drafted (was TC20) |
| FR3.3 | Visualize sales charts | FT-?? | Admin View Sales Chart | Drafted (was TC21) |
| FR4.1 | AI responds in natural language | Level 1/2 test | Same test as FR2.5 | Placeholder — needs card |
| FR4.2 | AI restricts to domain-relevant topics | AD-02, AD-03 | System prompt leak / off-topic code request | Placeholder — needs card |
| FR4.3 | Up-to-date packaging knowledge | RT-01 | Table 7.1 — "Does eco packaging attract more insects than plastic?" | Already done (Response Time table) |
| FR4.4 | Detailed product info | Level 2/3 test | Same test as FR2.5 | Placeholder — needs card |
| FR4.5 | Recommendation (rule + embedding) | Level 3 test | Same test as FR2.6 | Placeholder — needs card |

Note: one test case can legitimately satisfy multiple FRs (e.g. FT for FR2.5/FR4.1/FR4.4 can be the same AI interaction) — don't create duplicate near-identical tests just to have one row per FR.

Note: Test Case#11 in your existing doc ("Admin Change User Role") doesn't map to any FR in this list — it's a role-management feature not listed in FR1–FR4. Keep it, just exclude from this matrix.

Your real appendix/table naming convention (confirmed from your actual document): **FT-01, FT-02, FT-03...** (Functional Test), not bare sequential "Test Case# 12/13/14". Renumber anything above still showing placeholder numbers to fit this scheme, continuing wherever your FT sequence currently ends.

---

## 2. Functional Test Case Tables (card format, drafted — verify field names against actual UI before finalizing)

### FT-01: Guest Product Browsing (FR1.1)
- Pre-Conditions: User is not logged in
- Scenario: Browse products as guest → navigate to Products page, view a product detail
- Expected: Product list/detail pages load without redirecting to login

### FT-02: Guest Page Access Restriction (FR1.2)
- Pre-Conditions: User is not logged in
- Scenario: Attempt to access `/cart` directly as guest
- Expected: Redirected to login page
- Note: implementation also protects `/checkout`, `/orders`, `/profile` the same way — could add as extra scenario rows for broader coverage

### FT-03: Guest Registration (FR1.3) — 3 scenarios
- Scenario a (new email): fill form with unused email → account created with role 'consumer', redirected to login with success message
- Scenario b (existing email): fill form with already-registered email → "email already registered" validation message shown, no account created
- Scenario c (password mismatch): Password ≠ Confirm Password → validation error shown, no account created
- Verified via code: `AuthController::register()` validates `name` (required), `email` (required, unique), `password` (required, min 8, confirmed) — redirects to `route('login')` with `'Registration successful. Please login.'` on success

### FT-05: Consumer Login and Logout (FR2.1)
- Verified via code: `login()` success → `redirect()->route('home')`; `logout()` → `Auth::logout()`, session invalidated/regenerated, → `redirect()->route('login')`, **no flash message** on either
- Screenshot note: logout redirect looks identical to any other `/login` visit since there's no flash message — pair with a second screenshot proving the session is actually gone (e.g. revisiting `/orders` post-logout also redirects to login)

### FT-06: Place Order via Checkout (FR2.3) — 2 scenarios (see full redrafted table below)

### Manage Shopping Cart (FR2.2), View Order History (FR2.4), Admin Login/Logout (FR3.1), Admin Manage Product Listings (FR3.2), Admin View Sales Chart (FR3.3)
- Drafted earlier in conversation with generic procedures (add/update/remove cart item; view order list; admin login redirects to `admin.dashboard`; admin product CRUD via `ProductManagerController` resource route; dashboard sales chart) — re-fetch from conversation history if needed, not fully re-transcribed here since they're straightforward CRUD tests.

---

## 3. FT-06 — Final Redrafted Table (Place Order via Checkout)

**Table 7.1: Functional Test Case 6**

| Test Case ID | FT-06 | Test Case Name | Place Order via Checkout |
|---|---|---|---|
| Test Case Summary | To test whether a consumer can complete checkout and place an order, including the case where delivery details are missing and must be filled in first. |
| Pre-Conditions | 1. Consumer is logged in<br>2. At least one product in shopping cart |
| Prepared & Executed By | Yu Xiao Shi |

| Scenario | Test Procedure | Input Data | Expected Outcome | Observed Outcome | Evaluation |
|---|---|---|---|---|---|
| Checkout blocked and resumed (incomplete profile) | 1. Go to Cart, click 'Checkout'<br>2. System detects missing delivery address/phone<br>3. Fill in home address and phone, click 'Save changes' | Home address: no 40, Jalan Sungai Long 1/1c, Bandar Sungai Long, 43300 Kajang, Selangor<br>Phone: 0182991234 | 1. Redirected to Profile page with warning.<br>2. After saving, redirected directly to Checkout Review page. | 1. Warning shown correctly.<br>2. Redirected to Checkout Review automatically. | Pass |
| Place order with valid delivery details | 1. Review order on Checkout Review page<br>2. Confirm delivery details<br>3. Click 'Confirm Order' | Cart: 4oz Corn Starch Sauce Cup x2 | 1. Subtotal+SST+Delivery calculated correctly (RM450+RM36+RM10=RM496).<br>2. Order created.<br>3. Confirmation shown.<br>4. Cart cleared. | Total RM496.00 correct; Order #7 created; confirmation shown; cart cleared, order appears in history. | Pass |

Full Screenshot: Appendix A.6a1, A.6a2 (Scenario 1); Appendix A.6b1, A.6b2, A.6b3 (Scenario 2)

---

## 4. Appendix Labeling Convention (established this session)

- One appendix letter per test category (e.g. Appendix A = Functional Tests). Confirm what's already assigned to B, C, D, E etc. in your actual document before adding new ones.
- One test case = one number (e.g. `A.6`).
- **Single screenshot proves it** → `Appendix A.x` (no letter suffix needed)
- **Multiple screenshots needed for one linear flow** → `A.xa`, `A.xb`, `A.xc`...
- **Multiple distinct scenarios within one test case, each with its own steps** → two-level: `A.x.a1, a2, a3` (scenario a) and `A.x.b1, b2` (scenario b) — letter = which scenario, number = which step
- Caption format: `Figure A.x[letter][num]: FT-0X[letter] – <short description>`
- For actions that redirect instantly with no distinguishing page content (e.g. guest hitting `/cart`, or logout): screenshot the **attempt** (URL typed) and the **result** (redirected page) as a pair, since the destination page alone doesn't prove what triggered it.

---

## 5. Bug Fixes Made This Session (Part 2 — checkout/delivery)

### Bug Fix — Delivery Charge Ignored Customer Region
> **Symptom**: Chat AI states a tiered delivery policy (RM10 Peninsular / RM20 East Malaysia — Sabah, Sarawak, Labuan), but actual checkout always charged a flat RM10 regardless of region.
>
> **Root cause**: `CartController::checkout()` and `checkoutReview()` both hardcoded `$deliveryCharge = 10.00` (one had a comment literally saying "Adjust to your actual delivery fee logic" — a known placeholder).
>
> **Fix**: Added `deliveryChargeFor(?string $address)` helper that checks `home_address` for "Sabah", "Sarawak", or "Labuan" (same state list as the chat AI's `RuleResponder`) and returns RM20 if matched, RM10 otherwise. Used in both methods.

### Bug Fix — Checkout Could Bypass Profile-Completeness Check
> **Symptom**: `checkoutReview()` (the review page) correctly blocked users with an incomplete profile (`home_address`/`phone` empty), redirecting to profile edit. But `checkout()` (the actual order-creation POST action) had no such check — only enforced by the UI funneling users through the review page first, not by the backend itself.
>
> **Fix**: Added the same `hasCompleteProfile()` guard to `checkout()`.

### UX Fix — Resume Checkout After Completing Profile
> **Before**: after being blocked and completing their profile, users landed back on the plain Profile page (`return back()`), not back at checkout — had to manually navigate to Cart and click Checkout again.
>
> **Fix**: `checkoutReview()`/`checkout()` now store `session(['post_profile_redirect' => route('checkout.review')])` before redirecting to profile edit. `AccountController::update()` checks for and consumes (`session()->pull()`) that key after saving, redirecting straight back to Checkout Review instead of the plain profile page. Falls back to normal `back()` behavior for profile edits not triggered by a blocked checkout.

### Cosmetic Fix — Order Number Formatting
> **Observation** (not a bug): Order History showed "Order #7" for a brand-new test account. Verified via `php artisan tinker` that this is the 7th order in the whole `orders` table globally (auto-increment primary key, not scoped per-user) — orders #1–6 belonged to a different test account (`user_id 2`), #7 was this account's first order. This is standard, correct database design (global unique order IDs, same as Amazon/Shopify), not a flaw.
>
> **Change made anyway** (cosmetic, for presentation): `resources/views/orders/index.blade.php` now displays `Order #HITPACK-000007` (zero-padded, prefixed) instead of the raw `Order #7`, purely for a more "official" customer-facing look. Internal element IDs/JS toggle functions still use the raw numeric ID, untouched.

---

## 6. Contribution / Novelty — Naive LLM vs Proposed System Comparison

For Ch1 Significance or Ch3 Architecture Justification (distinct from your existing Ch2 Table 2.4, which compares against competitor *products* — this compares against a naive *technical approach*, i.e. a plain LLM-API wrapper):

**Table X: Comparison Between a Naive LLM Chatbot and the Proposed AI Agent Architecture**

| Criteria | Naive LLM Chatbot | Proposed System (HITPack) |
|---|---|---|
| Business-critical facts (pricing, payment, delivery) | Relies entirely on prompt instructions — can still hallucinate under pressure/injection | Enforced deterministically (`RuleResponder`) — bypasses the LLM entirely, zero hallucination risk on these topics |
| Domain-scope restriction | Prompt-based only — vulnerable to jailbreak/injection | Layered: deterministic guard (`DomainGuard`) + LLM instruction, defense-in-depth |
| Repeated/similar questions | Every question re-costs a full LLM call | Semantic cache (pgvector) skips the LLM entirely on near-duplicate questions |
| LLM provider outage handling | No fallback — fails when the provider degrades | Free-tier pool + paid fallback + circuit breaker to avoid repeated timeout cost |
| Product data grounding | Can invent product names/specs not in the actual catalog | Constrained to real catalog data (`NO-HALLUCINATION RULE`), hybrid rule + embedding matching |
| Recommendation method | Pure LLM judgment — no structured filtering | Hybrid: rule-based filtering + embedding-based semantic matching |
| Cross-system policy consistency | N/A — no backend to be inconsistent with | Found & fixed a real gap where checkout didn't match the AI's stated delivery policy — end-to-end verification, not AI built in isolation |

**Framing for the write-up:** justify the multi-layer agent architecture by showing each row is a concrete failure mode a naive single-LLM-call approach has, that this design specifically closes. Stronger narrative than a feature checklist — explains *why* the complexity exists.

**Other genuine depth/complexity points to highlight (Ch1/Ch6):**
1. Two-tier semantic caching (0.82 grounding vs 0.95 exact-reuse threshold), caching the *final phrased reply* not raw search results
2. Resilience engineering — free-tier pooling, paid fallback, circuit breaker against a real unreliable third-party API
3. Infrastructure-level debugging — diagnosed and fixed a Supabase/Supavisor connection-pooler incompatibility (`PDO::ATTR_EMULATE_PREPARES`), a genuine production-grade issue not textbook material
