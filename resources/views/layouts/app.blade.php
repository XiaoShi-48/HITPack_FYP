<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>HITPack – Your Trusted Eco-Packaging</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=DM+Serif+Display:ital@0;1&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <script src="https://cdn.jsdelivr.net/npm/@supabase/supabase-js@2"></script>

    <script>
        window.SUPABASE_URL      = "{{ config('supabase.url') }}";
        window.SUPABASE_ANON_KEY = "{{ config('supabase.anon_key') }}";
        window.SUPABASE_BUCKET   = "{{ config('supabase.storage_bucket', 'products') }}";
    </script>

    @stack('styles')
</head>
<body>

    <nav class="navbar navbar-expand-lg navbar-hitpack">
        <div class="container">
            <a class="navbar-brand d-flex align-items-center gap-2" href="{{ url('/homepage') }}">
                HITPack
            </a>

            <button class="navbar-toggler border-0" type="button"
                    data-bs-toggle="collapse" data-bs-target="#mainNav"
                    aria-controls="mainNav" aria-expanded="false" aria-label="Toggle navigation">
                <i class="bi bi-list fs-4"></i>
            </button>

            <div class="collapse navbar-collapse" id="mainNav">
                <ul class="navbar-nav ms-auto align-items-center gap-1">
                <li class="nav-item"><a class="nav-link" href="{{ route('product.index') }}">Products</a></li>

                <!--Cart only show for authenticated user-->
                @auth   
                    <li class="nav-item"><a class="nav-link" href="{{ route('cart.index') }}">Cart</a></li>
                @endauth

                <li class="nav-item"><a class="nav-link" href="{{ route('about') }}">About</a></li>
                <li class="nav-item"><a class="nav-link" href="{{ route('sustainability') }}">Sustainability</a></li>
                
                <!--CONDITION 1: VISITOR IS A GUEST-->
                @guest
                    <li class="nav-item ms-2">
                        <a href="/register" class="btn-nav-outline">Register</a>
                    </li>
                    <li class="nav-item ms-1" style="padding: 10px;">
                        <a href="/login" class="btn-nav-solid">Login</a>
                    </li>
                @endguest
                
                <!--CONDITION 2: VISITOR IS LOGGED IN-->
                @auth
                    <li class="nav-item dropdown ms-2">
                        <a class="nav-link dropdown-toggle d-flex align-items-center gap-2" href="#" id="userDropdown" role="button" data-bs-toggle="dropdown" aria-expanded="false" style="color: var(--green-dark); font-weight: 500; cursor: pointer;">
                            <i class="bi bi-person-circle fs-5"></i>
                            {{ Auth::user()->name }}
                        </a>
                        <ul class="dropdown-menu dropdown-menu-end border-0 shadow-sm" aria-labelledby="userDropdown" style="border-radius: 8px; margin-top: 10px;">
                            
                            @if(Auth::user()->role === 'admin')
                                <li>
                                    <a class="dropdown-item py-2" href="{{ url('/admin/dashboard') }}">
                                        <i class="bi bi-speedometer2 me-2"></i> Admin Dashboard
                                    </a>
                                </li>
                                <li><hr class="dropdown-divider"></li>
                            @endif

                            <!--Profile Link-->
                            <li>
                                <a class="dropdown-item py-2" href="{{ route('profile.edit') }}">
                                    <i class="bi bi-person me-2"></i> My Profile
                                </a>
                            </li>

                            <!--Order History Link-->
                            <li>
                                <a class="dropdown-item py-2" href="{{ route('orders.index') }}">
                                    <i class="bi bi-clock-history me-2"></i> Order History
                                </a>
                            </li>

                            <li><hr class="dropdown-divider"></li>

                            <!-- Logout Link-->
                            <li>
                                <a class="dropdown-item text-danger py-2" href="{{ route('logout') }}"
                                onclick="event.preventDefault(); document.getElementById('logout-form').submit();">
                                    <i class="bi bi-box-arrow-right me-2"></i> Logout
                                </a>
                            </li>
                        </ul>
                    </li>

                    <!--Hidden Logout Form required for Laravel POST security-->
                    <form id="logout-form" action="{{ route('logout') }}" method="POST" style="display: none;">
                        @csrf
                        <input type="hidden" name="guard" value="web">
                    </form>
                @endauth
            </ul>
            </div>
        </div>
    </nav>

    <!-- Slot for each page's content injection -->
    <main>
        @yield('content')
    </main>

    <footer class="site-footer">
        <div class="container">
            <div class="row g-4">

                <div class="col-lg-4 col-md-6">
                    <div class="footer-brand">
                        <i class="bi bi-leaf-fill" style="color: var(--green-light); font-size:1rem;"></i>
                        HITPack
                    </div>
                    <p class="footer-tagline mt-2">Packaging the planet's future — biodegradable, compostable, and 100% recyclable.</p>
                </div>

                <div class="col-lg-2 col-md-3 col-6">
                    <div class="footer-heading">Products</div>
                    <a href="{{ route('product.index', ['category' => 'Cups']) }}" class="footer-link">Cups</a>
                    <a href="{{ route('product.index', ['category' => 'Containers']) }}" class="footer-link">Containers</a>
                    <a href="{{ route('product.index', ['category' => 'Utensils']) }}" class="footer-link">Utensils</a>
                    <a href="{{ route('product.index', ['category' => 'Carry Bags']) }}" class="footer-link">Carry Bags</a>
                    <a href="{{ route('product.index', ['category' => 'Trays']) }}" class="footer-link">Trays</a>
                </div>

                <div class="col-lg-2 col-md-3 col-6">
                    <div class="footer-heading">Company</div>
                    <a href="{{ route('about') }}" class="footer-link">About Us</a>
                    <a href="{{ route('sustainability') }}" class="footer-link">Sustainability</a>
                </div>

                <div class="col-lg-2 col-md-3 col-6">
                    <div class="footer-heading">Support</div>
                    <a href="{{ route('shipping') }}" class="footer-link">Shipping</a>
                </div>

            </div>

            <hr class="footer-divider">

            <div class="d-flex flex-wrap justify-content-between align-items-center">
                <div class="footer-bottom">
                    &copy; {{ date('Y') }} HITPack. All rights reserved.
                </div>
            </div>
        </div>
    </footer>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

    @stack('scripts')
    @include('components.chat-widget')

    @guest
        @include('auth._login-modal')
    @endguest
</body>
</html>