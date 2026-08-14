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

// These labels must match the button text from ChatChips.php, in every supported language.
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

// Opens the chat window, remembers it's open for the next page load,
// and loads the conversation history if it hasn't been loaded yet.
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

// Hides the chat window and remembers it's closed
// so it stays closed on the next page load.
function closeChatWidget() {
    isOpen = false;
    chatWindow.classList.remove('open');
    localStorage.setItem(OPEN_KEY, '0');
}

// Returns this browser's chat session ID
// generating and saving a new one if none exists yet.
function getSessionId() {
    let id = localStorage.getItem(SESSION_KEY);
    if (!id) {
        id = crypto.randomUUID();
        localStorage.setItem(SESSION_KEY, id);
    }
    return id;
}

// Returns the current time formatted for display, e.g. "10:34 PM".
function timeNow() {
    return new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
}

// Displays the initial greeting message and quick-reply buttons when the chat opens with no
// prior conversation history.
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

// Opens the chat if it's closed, closes it if it's open.
chatToggle.addEventListener('click', () => {
    if (isOpen) {
        closeChatWidget();
    } else {
        openChat();
    }
});

// Formats a carton count as text, e.g. "1 carton" or "3 cartons".
function pluralCartons(n) {
    return n + ' carton' + (n > 1 ? 's' : '');
}

// If the user was trying to add something to their cart before logging in, the chat will have saved that action in localStorage. 
async function checkPendingCartAction() {
    // Only run this check if the user is logged in, otherwise it will keep asking them to log in.
    if (!window.HITPACK_AUTHENTICATED) return;    
    // Retrieve it
    const raw = localStorage.getItem('hitpack_pending_cart_action');
    if (!raw) return;
    // Then remove it so it doesn't keep asking on every page load.
    localStorage.removeItem('hitpack_pending_cart_action');

    let items;
    try {
        items = JSON.parse(raw);
    } catch (e) {
        return;
    }
    if (!Array.isArray(items) || items.length === 0) return;

    // Make sure the chat is open and the history is loaded before showing the message.
    if (!isOpen) {
        await openChat();
    } else if (!historyLoaded) {
        await loadHistory();
        historyLoaded = true;
    }

    // Build a summary of the items
    // e.g. "2 cartons of ABC123 and 1 carton of XYZ789"
    const summary = items.map(i => `${pluralCartons(i.cartons)} of ${i.code}`).join(', ');
    const confirmLabel = 'Yes, add ' + items.map(i => `${pluralCartons(i.cartons)} of ${i.code}`).join(' and ') + ' to cart';

    // Show a message asking the user if they want to add the items to their cart
    appendAgentMsg(
        `Welcome back! Before logging in you were trying to add ${summary} to your cart — add it now?`,
        [],
        [confirmLabel, 'No thanks'],
        null
    );
}

// Runs once when the page loads, to reopen the chat window if it was open before this page navigation.
(async () => {
    if (localStorage.getItem(OPEN_KEY) === '1') {
        await openChat();
    }
    await checkPendingCartAction();
})();

// Closes the chat window when the X button is clicked.
chatClose.addEventListener('click', () => {
    closeChatWidget();
});

// Clears the current conversation, both on screen and on the server.
chatClear.addEventListener('click', async () => {
    // 1. Ask the user to confirm, since this can't be undone.
    if (!confirm('Clear this conversation? This cannot be undone.')) return;

    try {
        // 2. Tell the server to delete this session's saved messages.
        await fetch('/chat/clear', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
            },
            body: JSON.stringify({ session_id: getSessionId() }),
        });
    } catch (err) {
        // Even if this request fails, still clear the window so it doesn't look frozen —
        // the next message sent will re-sync with the server anyway.
    }

    // 3. Reset the visible chat window back to the welcome message.
    chatMessages.innerHTML = '';
    renderWelcome();
});

// quick replies (delegated — works for dynamically added buttons too)
chatMessages.addEventListener('click', e => {
    if (!e.target.classList.contains('quick-reply')) return;

    const msg = e.target.dataset.msg;

    if (msg === 'Log in') {
        // Save the pending cart item so checkPendingCartAction() can resume it after login.
        if (window.__pendingCartAction) {
            localStorage.setItem('hitpack_pending_cart_action', JSON.stringify(window.__pendingCartAction));
        }

        // check if user is logged in, if not, open the login modal
        // guest only
        if (typeof openLoginModal === 'function') {
            openLoginModal();
        }
        return;
    }

    // These buttons link to real pages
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

// Adds the customer's own message bubble to the chat window.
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

// Shows an animated "typing…" bubble while waiting for the AI's reply.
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

// Removes the "typing…" bubble once the AI's reply has arrived.
function removeTyping() {
    document.getElementById('typingMsg')?.remove();
}

// Adds the AI's message bubble to the chat window
// including any product cards and quick-reply buttons.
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

    // If the AI's message included a cart action that requires login, 
    // save it in a global variable 
    // so it can be processed after the user logs in.
    if (cartAction && cartAction.type === 'login_required') {
        window.__pendingCartAction = cartAction.pending_items ?? null;
    }

    // 3. Build quick replies
    // These are the buttons that appear below the AI's message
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

// Scrolls the chat window down to the latest message.
function scrollBottom() {
    chatMessages.scrollTop = chatMessages.scrollHeight;
}

// Escapes HTML special characters 
// avoid user-typed text break the page layout or run as code.
function escHtml(str) {
    return String(str).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

// Loads and displays this session's past messages when the chat window is first opened.
async function loadHistory() {
    const sessionId = getSessionId();

    try {
        //get the chat history from the server for this session ID
        const res = await fetch(`/chat/history?session_id=${sessionId}`);
        const data = await res.json();

        chatMessages.innerHTML = '';

        //if no history, show the welcome message
        if (!data.messages || data.messages.length === 0) {
            renderWelcome();
            return;
        }

        //else, display the history messages in order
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

// Sends the customer's message to the backend and displays the AI's reply.
async function sendMessage(text) {
    if (!text || isLoading) return;
    chatInput.value = '';
    isLoading = true;
    chatSend.disabled = true;

    // 1. Show the customer's own message immediately, plus a "typing…" indicator.
    appendUserMsg(text);
    appendTyping();

    try {
        // 2. POST the message to the backend chat endpoint.
        const res = await fetch('/chat', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
            },
            body: JSON.stringify({ message: text, session_id: getSessionId() }),
        });

        const data = await res.json();
        removeTyping(); // 3. Remove "typing…" once a response comes back.

        // 4. Save the session ID if the server changed it, so every future message uses the same, correct conversation.
        // the server may return a different session_id than the one we sent after logout 
        if (data.session_id && data.session_id !== getSessionId()) {
            localStorage.setItem(SESSION_KEY, data.session_id);
        }

        // 5. Display the AI's reply or an error message.
        if (data.reply) {
            appendAgentMsg(data.reply, data.products ?? [], data.suggestions ?? [], data.cart_action ?? null);
        } else {
            appendAgentMsg('Sorry, something went wrong. Please try again.');
        }
    } catch (err) {
        removeTyping();
        appendAgentMsg('Connection error. Please try again.');
    }

    // 6. Re-enable the input box for the next message.
    isLoading = false;
    chatSend.disabled = false;
    chatInput.focus();
}
</script>