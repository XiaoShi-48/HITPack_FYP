<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>HITPack Admin Dashboard</title>

    @vite(['resources/css/admin.css', 'resources/js/app.js'])

    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">
</head>

<body class="admin-body">

    <!-- MOBILE TOP BAR -->
    <div class="mobile-top-bar">
        <button class="icon-btn" id="sidebarToggle">
            <i class="bi bi-list"></i>
        </button>
        <strong>HITPack Admin</strong>
    </div>

    <!-- OVERLAY -->
    <div class="sidebar-overlay" id="sidebarOverlay"></div>

    <div class="admin-wrapper">
        <aside class="admin-sidebar">
            <div class="sidebar-brand">HITPack <span>Admin</span></div>

            <nav class="sidebar-nav">
                <a href="{{ route('admin.dashboard') }}"
                   class="{{ request()->routeIs('admin.dashboard') ? 'active' : '' }}">
                    <i class="bi bi-speedometer2"></i> Dashboard
                </a>

                <a href="{{ route('admin.products.index') }}"
                   class="{{ request()->routeIs('admin.products.*') ? 'active' : '' }}">
                    <i class="bi bi-box-seam"></i> Products
                </a>

                <a href="{{ route('admin.orders.index') }}"
                   class="{{ request()->routeIs('admin.orders.*') ? 'active' : '' }}">
                    <i class="bi bi-receipt"></i> Orders
                </a>

                <a href="{{ route('admin.forecast.index') }}"
                   class="{{ request()->routeIs('admin.forecast.*') ? 'active' : '' }}">
                    <i class="bi bi-graph-up-arrow"></i> Forecast
                </a>

                <a href="{{ route('admin.settings.edit') }}"
                    class="{{ request()->routeIs('admin.settings.*') ? 'active' : '' }}">
                    <i class="bi bi-gear"></i> Settings
                </a>

                <a href="{{ route('logout') }}"
                   onclick="event.preventDefault(); document.getElementById('admin-logout-form').submit();">
                    <i class="bi bi-box-arrow-right"></i> Logout
                </a>
            </nav>

            <form id="admin-logout-form" action="{{ route('logout') }}" method="POST" style="display: none;">
                @csrf
                <input type="hidden" name="guard" value="admin">
            </form>
        </aside>

        <main class="admin-content">
            <header class="admin-header">
                <div class="header-title">@yield('title')</div>
            </header>

            <div class="admin-inner">
                @yield('content')
            </div>
        </main>
    </div>

    <!-- CHART.JS (LOAD ONCE, BEFORE ANY RESIZE LOGIC) -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

    <!-- SIDEBAR + CHART RESIZE LOGIC -->
    <script>
        const sidebar = document.querySelector('.admin-sidebar');
        const toggle  = document.getElementById('sidebarToggle');
        const overlay = document.getElementById('sidebarOverlay');

        toggle?.addEventListener('click', () => {
            sidebar.classList.toggle('open');
            overlay.classList.toggle('show');
        });

        overlay?.addEventListener('click', () => {
            sidebar.classList.remove('open');
            overlay.classList.remove('show');
        });

        document.querySelectorAll('.sidebar-nav a').forEach(link => {
            link.addEventListener('click', () => {
                if (window.innerWidth <= 1024) {
                    sidebar.classList.remove('open');
                    overlay.classList.remove('show');
                }
            });
        });
    </script>

    <!-- PAGE-SPECIFIC SCRIPTS -->
    @stack('page-scripts')

</body>
</html>