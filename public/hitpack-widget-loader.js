/**
 * HITPack AI Assistant — embeddable floating widget loader.
 * Include on any external site with:
 *   <script src="https://YOUR-HITPACK-URL/hitpack-widget-loader.js"></script>
 * No other setup needed — this creates the floating bubble and chat window itself.
 */
(function () {
    var HITPACK_ORIGIN = document.currentScript.src.replace(/\/hitpack-widget-loader\.js.*$/, '');

    var CLOSED_SIZE = { width: '86px', height: '86px' };
    var OPEN_SIZE = { width: '420px', height: '700px' };

    var iframe = document.createElement('iframe');
    iframe.src = HITPACK_ORIGIN + '/chat-widget-embed';
    iframe.title = 'HITPack AI Assistant';
    iframe.style.position = 'fixed';
    iframe.style.bottom = '0';
    iframe.style.right = '0';
    iframe.style.width = CLOSED_SIZE.width;
    iframe.style.height = CLOSED_SIZE.height;
    iframe.style.border = 'none';
    iframe.style.background = 'transparent';
    iframe.style.zIndex = '2147483647';
    iframe.style.colorScheme = 'light';
    iframe.allowTransparency = 'true';

    document.addEventListener('DOMContentLoaded', function () {
        document.body.appendChild(iframe);
    });
    if (document.readyState === 'complete' || document.readyState === 'interactive') {
        document.body.appendChild(iframe);
    }

    // The embed page posts { hitpackWidget: true, open: bool } whenever the bubble/window toggles,
    // since an iframe can't grow past its own box on its own — the host page has to resize it.
    window.addEventListener('message', function (e) {
        if (e.origin !== HITPACK_ORIGIN || !e.data || !e.data.hitpackWidget) return;
        var size = e.data.open ? OPEN_SIZE : CLOSED_SIZE;
        iframe.style.width = size.width;
        iframe.style.height = size.height;
    });
})();
