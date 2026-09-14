# HITPack - Q&A Code Index

Open this file during Q&A. Choose the question, open the code, then explain the decision and one example. Method names remain useful if line numbers change.

## Start here

- **Overall flow:** `ChatController::handle()` -> `OpenRouterService::chat()` -> the selected handler.
- **Recommendation path:** extract requirements -> clarify if needed -> retrieve/filter products -> optionally generate a reply.
- **Purchase path:** resolve product and quantity -> require login -> validate stock -> add to cart.
- These are branches. Every message does not use every step or two LLM calls.

## Find the right code

| Examiner asks | Open here | Short explanation |
|---|---|---|
| Where does a message start? | [ChatController - handle](app/Http/Controllers/ChatController.php#L88) | Resolves the conversation and tries supported shortcuts before AI routing. |
| How do you separate sessions? | [ChatController - resolveConversation](app/Http/Controllers/ChatController.php#L487) | Resolves conversation ownership for the current session/account. |
| How is the processing path chosen? | [OpenRouterService - chat](app/Services/OpenRouterService.php#L43) | Selects rules, scenarios, knowledge or product-related processing. |
| How do simple answers avoid generation? | [RuleResponder - respond](app/Services/Chat/RuleResponder.php#L8) | Returns stored answers for recognised questions. |
| How do you recognise a business? | [ScenarioResponder - respond](app/Services/Chat/ScenarioResponder.php#L43) | Maps recognised scenarios to categories and follow-up questions. |
| How are requirements extracted? | [IntentExtractor - extract](app/Services/Chat/IntentExtractor.php#L27) | Requests structured category, size, budget and clarification information. |
| What does the JSON parsing do? | [IntentExtractor - parseResponse](app/Services/Chat/IntentExtractor.php#L275) | Decodes the output, rejects non-arrays and supplies missing defaults. |
| How are products recommended? | [ProductRecommender - recommend](app/Services/Chat/ProductRecommender.php#L11) | Retrieves candidates, applies requirements and ranks results. Some unmatched filters permit alternatives. |
| Where is semantic retrieval? | [SupabaseService - semanticSearch](app/Services/SupabaseService.php#L216) | Uses embeddings to retrieve related products. |
| How are cartons calculated? | [CartonCalculator - calculate](app/Services/Chat/CartonCalculator.php#L8) | Rounds required pieces divided by pieces per carton upwards. Example: 4,000 / 300 requires 14 cartons. |
| How does "yes" use context? | [ChatController - handle](app/Http/Controllers/ChatController.php#L88) | Find the affirmation branch: it uses the previous selection and pending purchase details. |
| How do you check login? | [PurchaseResponder - respond](app/Services/Chat/PurchaseResponder.php#L17) | Requires a user account before executing a cart addition. |
| How do you prevent excess cart quantities? | [CartService - addToCart](app/Services/CartService.php#L68) | Checks existing plus requested cartons against product stock. |
| When is web search used? | [KnowledgeFallbackService - resolve](app/Services/Chat/KnowledgeFallbackService.php#L21) | Checks the knowledge cache first; searches Tavily after a miss. |
| How do model alternatives work? | [LLMClient - reply](app/Services/Chat/LLMClient.php#L16) | Runs allowed free requests in parallel and checks results in configured order. Paid fallback requires credit eligibility. |
| Why skip another free attempt? | [OpenRouterService - chat](app/Services/OpenRouterService.php#L43) | Find `skipFreeTierForReply`: the extraction fallback flag avoids another free-model batch. |
| What if credit is unknown? | [OpenRouterRateLimiter - paidFallbackAvailable](app/Services/Chat/OpenRouterRateLimiter.php#L59) | Blocks paid calls when the balance cannot be confirmed or is below the minimum. |
| How is reasoning leakage handled? | [LLMClient - processResponse](app/Services/Chat/LLMClient.php#L99) | Removes recognised patterns and rejects replies that still match leakage checks. |
| How do you restrict off-topic requests? | [DomainGuard - block](app/Services/Chat/DomainGuard.php#L10) | Screens defined off-topic patterns inside the orchestrator. |
| Where are model instructions? | [PromptBuilder - system](app/Services/Chat/PromptBuilder.php#L8) | Builds instructions for catalogue grounding and supported behaviour. |
| How is history saved? | [ChatController - persistChatTurn](app/Http/Controllers/ChatController.php#L640) | Saves the customer message and assistant result for later turns. |

## Important distinctions

- Parallel models are not ranked for the "best" answer.
- Skipping free models does not mean skipping all reply generation.
- The extraction fallback flag also covers the safe-default failure path.
- DomainGuard is not the first check for every request.
- A close cache match also needs matching language for direct answer reuse.
- Adding to cart does not place an order or reserve stock.
- Prompt rules and pattern checks reduce errors; they do not guarantee perfect outputs.

## How to explain any snippet

1. **Input:** What information arrives here?
2. **Decision:** What condition does this code check?
3. **Result:** What does it return or change?
4. **Example:** Relate it to the nasi lemak demo.

Keep the first answer short. Open a supporting method only if the examiner asks for more detail.
