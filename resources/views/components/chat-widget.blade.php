<button class="chat-bubble" id="chatToggle" aria-label="Open assistant">
    <i class="bi bi-stars"></i>
</button>

<div class="chat-window" id="chatWindow">

    <div class="chat-header">
        <div class="chat-header-left">
            <div class="chat-avatar">
                <i class="bi bi-leaf-fill"></i>
            </div>
            <div>
                <div class="chat-header-name">HITPack Assistant</div>
                <div class="chat-header-status">Online</div>
            </div>
        </div>
        <div class="chat-header-actions">
            <button class="chat-clear" id="chatClear" aria-label="Clear conversation" title="Clear conversation">
                <i class="bi bi-arrow-counterclockwise"></i>
            </button>
            <button class="chat-close" id="chatClose" aria-label="Close">
                <i class="bi bi-x-lg"></i>
            </button>
        </div>
    </div>

    <div class="chat-messages" id="chatMessages"></div>

    <div class="chat-input-area">
        <input
            type="text"
            class="chat-input"
            id="chatInput"
            placeholder="Ask about biodegradable packaging..."
            autocomplete="off"
            maxlength="500"
        />
        <button class="chat-send" id="chatSend" aria-label="Send">
            <i class="bi bi-send-fill"></i>
        </button>
    </div>
</div>

<script>
window.HITPACK_AUTHENTICATED = @json(auth()->check());

// Localized labels for chips that trigger a real page navigation instead of a chat message — kept
// in sync with ChatChips.php (single source of truth) so a click is recognized regardless of which
// language the conversation is in. Found this session that "Lihat troli" (the Malay "View cart"
// label) fell through to the AI chat path instead of navigating, because this check only ever
// matched the English literal.
const VIEW_CART_LABELS = @json(\App\Services\Chat\ChatChips::variants('view_cart'));
const CHECKOUT_LABELS  = @json(\App\Services\Chat\ChatChips::variants('checkout'));

const chatToggle   = document.getElementById('chatToggle');
const chatWindow   = document.getElementById('chatWindow');
const chatClose    = document.getElementById('chatClose');
const chatClear    = document.getElementById('chatClear');
const chatMessages = document.getElementById('chatMessages');
const chatInput    = document.getElementById('chatInput');
const chatSend     = document.getElementById('chatSend');

const SESSION_KEY = 'hitpack_chat_session_id';
const OPEN_KEY = 'hitpack_chat_open';

let isOpen      = false;
let isLoading   = false;
let historyLoaded = false;

// Each "View" / product link is a full page navigation (this isn't an SPA),
// so the widget script reloads from scratch on every page. Without this,
// the open/closed state resets to closed every time even though the
// conversation itself is preserved server-side — it looks like the chat
// "turned off" mid-flow. Persisting the open flag lets it pick back up
// automatically instead of forcing the user to reopen it themselves.
async function openChat() {
    isOpen = true;
    chatWindow.classList.add('open');
    localStorage.setItem(OPEN_KEY, '1');
    chatInput.focus();
    if (!historyLoaded) {
        await loadHistory();
        historyLoaded = true;
    }
}

function closeChatWidget() {
    isOpen = false;
    chatWindow.classList.remove('open');
    localStorage.setItem(OPEN_KEY, '0');
}

function getSessionId() {
    let id = localStorage.getItem(SESSION_KEY);
    if (!id) {
        id = crypto.randomUUID();
        localStorage.setItem(SESSION_KEY, id);
    }
    return id;
}

function timeNow() {
    return new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
}

function setTime(el, prefix = '') {
    el.textContent = prefix + timeNow();
}

function renderWelcome() {
    const el = document.createElement('div');
    el.className = 'msg agent';
    el.innerHTML = `
        <div class="msg-avatar"><i class="bi bi-leaf-fill"></i></div>
        <div>
            <div class="msg-bubble">
                Hello! Welcome to HITPack 🌿<br>
                I'm your assistant for sustainable packaging solutions.<br><br>
                I can help you with product information, material specs, and recommend the right biodegradable packaging for your needs.
            </div>
            <div class="quick-replies">
                <button class="quick-reply" data-msg="Get a recommendation">Get a recommendation</button>
                <button class="quick-reply" data-msg="What products do you have?">Browse products</button>
                <button class="quick-reply" data-msg="Tell me about biodegradable packaging">What is biodegradable?</button>
            </div>
            <div class="msg-time">HITPack Agent · ${timeNow()}</div>
        </div>`;
    chatMessages.appendChild(el);
}

// toggle open/close
chatToggle.addEventListener('click', () => {
    if (isOpen) {
        closeChatWidget();
    } else {
        openChat();
    }
});

function pluralCartons(n) {
    return n + ' carton' + (n > 1 ? 's' : '');
}

// If the user hit "log in first" while trying to add something specific
// (the per-card Add to Cart button always names an explicit code), resume
// it as a confirmation once they're back and logged in — never add
// silently, since that would mutate their cart without them asking again
// in this session.
async function checkPendingCartAction() {
    if (!window.HITPACK_AUTHENTICATED) return;

    const raw = localStorage.getItem('hitpack_pending_cart_action');
    if (!raw) return;
    localStorage.removeItem('hitpack_pending_cart_action');

    let items;
    try {
        items = JSON.parse(raw);
    } catch (e) {
        return;
    }
    if (!Array.isArray(items) || items.length === 0) return;

    if (!isOpen) {
        await openChat();
    } else if (!historyLoaded) {
        await loadHistory();
        historyLoaded = true;
    }

    const summary = items.map(i => `${pluralCartons(i.cartons)} of ${i.code}`).join(', ');
    const confirmLabel = 'Yes, add ' + items.map(i => `${pluralCartons(i.cartons)} of ${i.code}`).join(' and ') + ' to cart';

    appendAgentMsg(
        `Welcome back! Before logging in you were trying to add ${summary} to your cart — add it now?`,
        [],
        [confirmLabel, 'No thanks'],
        null
    );
}

// Restore open state after a full page navigation.
(async () => {
    if (localStorage.getItem(OPEN_KEY) === '1') {
        await openChat();
    }
    await checkPendingCartAction();
})();

chatClose.addEventListener('click', () => {
    closeChatWidget();
});

chatClear.addEventListener('click', async () => {
    if (!confirm('Clear this conversation? This cannot be undone.')) return;

    try {
        await fetch('/chat/clear', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
            },
            body: JSON.stringify({ session_id: getSessionId() }),
        });
    } catch (err) {
        // Best-effort — even if the request fails, still reset the visible window so the widget
        // doesn't look stuck; the next real message will re-sync with whatever the server has.
    }

    chatMessages.innerHTML = '';
    renderWelcome();
});

// quick replies (delegated — works for dynamically added buttons too)
chatMessages.addEventListener('click', e => {
    if (!e.target.classList.contains('quick-reply')) return;

    const msg = e.target.dataset.msg;

    if (msg === 'Log in') {
        if (window.__pendingCartAction) {
            localStorage.setItem('hitpack_pending_cart_action', JSON.stringify(window.__pendingCartAction));
        }
        if (typeof openLoginModal === 'function') {
            openLoginModal();
        }
        return;
    }

    // These describe real pages, not chat questions — sending them as chat
    // text either does nothing useful (a semantic search on the literal
    // phrase "View cart") or actively does the wrong thing ("Checkout"
    // matches PurchaseResponder's purchase-intent regex and silently adds
    // another item to the cart instead of navigating anywhere).
    if (VIEW_CART_LABELS.includes(msg)) {
        window.location.href = '/cart';
        return;
    }

    if (CHECKOUT_LABELS.includes(msg)) {
        window.location.href = '/checkout/review';
        return;
    }

    if (msg === 'No thanks') {
        e.target.closest('.quick-replies')?.remove();
        return;
    }

    sendMessage(msg);
});

// send on enter
chatInput.addEventListener('keydown', e => {
    if (e.key === 'Enter' && !e.shiftKey) {
        e.preventDefault();
        sendMessage(chatInput.value.trim());
    }
});

chatSend.addEventListener('click', () => sendMessage(chatInput.value.trim()));

function appendUserMsg(text) {
    const el = document.createElement('div');
    el.className = 'msg user';
    el.innerHTML = `
        <div class="msg-avatar"><i class="bi bi-person-fill"></i></div>
        <div>
            <div class="msg-bubble">${escHtml(text)}</div>
            <div class="msg-time">${timeNow()}</div>
        </div>`;
    chatMessages.appendChild(el);
    scrollBottom();
}

function appendTyping() {
    const el = document.createElement('div');
    el.className = 'msg agent';
    el.id = 'typingMsg';
    el.innerHTML = `
        <div class="msg-avatar"><i class="bi bi-leaf-fill"></i></div>
        <div class="msg-bubble">
            <div class="typing-indicator">
                <span></span><span></span><span></span>
            </div>
        </div>`;
    chatMessages.appendChild(el);
    scrollBottom();
}

function removeTyping() {
    document.getElementById('typingMsg')?.remove();
}

function appendAgentMsg(text, products = [], suggestions = [], cartAction = null) {
    const el = document.createElement('div');
    el.className = 'msg agent';

    // 1. Clean format markdown bold items and structural lines
    let formattedText = text
        .replace(/(?:\r?\n|\s)- \*\*(.*?)\*\*:/g, '<br><span class="feature-item"><strong>$1</strong>:</span>')
        .replace(/\*\*(.*?)\*\*/g, '<strong>$1</strong>');

    // 2. Build product cards inside their item wrappers
    let productHtml = '';
    if (products && products.length > 0) {
        productHtml = `<div class="chat-products">` +
            products.map(p => `
            <div class="chat-product-item">
                <a href="/product/${p.slug}" class="chat-product-card">
                    <img src="${p.image ?? ''}" class="chat-product-img" alt="${escHtml(p.name)}" onerror="this.style.display='none'">
                    <div class="chat-product-info">
                        <div class="chat-product-code">${escHtml(p.code ?? '')}</div>
                        <div class="chat-product-name">${escHtml(p.name)}</div>
                        <div class="chat-product-price">RM ${parseFloat(p.price).toFixed(2)}</div>
                    </div>
                    <i class="bi bi-chevron-right" style="color:#b5b3a8;font-size:.75rem;"></i>
                </a>
                <div class="chat-product-actions">
                    <a href="/product/${p.slug}" class="chat-action-btn primary">
                        <i class="bi bi-eye" style="font-size:.75rem;"></i> View
                    </a>
                    <button class="chat-action-btn quick-reply" data-msg="View Details for ${escHtml(p.code)}">
                        <i class="bi bi-info-circle" style="font-size:.75rem;"></i> Details
                    </button>
                    <button class="chat-action-btn quick-reply" data-msg="How many cartons of ${escHtml(p.code)} do I need?">
                        <i class="bi bi-calculator" style="font-size:.75rem;"></i> Calculate
                    </button>
                    <button class="chat-action-btn quick-reply" data-msg="Add 1 carton of ${escHtml(p.code)} to cart">
                        <i class="bi bi-cart-plus" style="font-size:.75rem;"></i> Add to Cart
                    </button>
                </div>
            </div>`).join('') + `</div>`;
    }

    if (cartAction && cartAction.type === 'login_required') {
        window.__pendingCartAction = cartAction.pending_items ?? null;
    }

    // 3. Build quick replies (These stay OUTSIDE the bubble so they look like floating options)
    let suggestionsHtml = '';
    if (suggestions && suggestions.length > 0) {
        suggestionsHtml = `<div class="quick-replies">` +
            suggestions.map(s => `<button class="quick-reply" data-msg="${escHtml(s)}">${escHtml(s)}</button>`).join('') + 
            `</div>`;
    }

    // 4. Assemble: Text and products now sit nested inside the light green bubble
    el.innerHTML = `
    <div class="msg-avatar"><i class="bi bi-leaf-fill"></i></div>
    <div class="msg-body-wrapper">
        <div class="msg-bubble">
            <div class="bubble-text">${formattedText}</div>
            ${productHtml}
        </div>
        <!-- Placed perfectly outside the bubble, but locked to the body wrapper width -->
        ${suggestionsHtml} 
        <div class="msg-time">HITPack Agent · ${timeNow()}</div>
    </div>`;

    chatMessages.appendChild(el);
    scrollBottom();
}

function scrollBottom() {
    chatMessages.scrollTop = chatMessages.scrollHeight;
}

function escHtml(str) {
    return String(str).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

async function loadHistory() {
    const sessionId = getSessionId();

    try {
        const res = await fetch(`/chat/history?session_id=${sessionId}`);
        const data = await res.json();

        chatMessages.innerHTML = '';

        if (!data.messages || data.messages.length === 0) {
            renderWelcome();
            return;
        }

        data.messages.forEach(m => {
            if (m.role === 'user') {
                appendUserMsg(m.content);
            } else {
                appendAgentMsg(m.content, m.products ?? [], m.suggestions ?? [], m.cart_action ?? null);
            }
        });
    } catch (err) {
        renderWelcome();
    }
}

async function sendMessage(text) {
    if (!text || isLoading) return;
    chatInput.value = '';
    isLoading = true;
    chatSend.disabled = true;

    appendUserMsg(text);
    appendTyping();

    try {
        const res = await fetch('/chat', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
            },
            body: JSON.stringify({ message: text, session_id: getSessionId() }),
        });

        const data = await res.json();
        removeTyping();

        // The server can swap in a brand-new session_id (e.g. logged out and the browser's stored one
        // turned out to still be linked to a real account from before) — persist whatever it returns so
        // the next message consistently targets the same, correct conversation instead of bouncing
        // between the rejected old ID and a fresh one every single turn.
        if (data.session_id && data.session_id !== getSessionId()) {
            localStorage.setItem(SESSION_KEY, data.session_id);
        }

        if (data.reply) {
            appendAgentMsg(data.reply, data.products ?? [], data.suggestions ?? [], data.cart_action ?? null);
        } else {
            appendAgentMsg('Sorry, something went wrong. Please try again.');
        }
    } catch (err) {
        removeTyping();
        appendAgentMsg('Connection error. Please try again.');
    }

    isLoading = false;
    chatSend.disabled = false;
    chatInput.focus();
}
</script>