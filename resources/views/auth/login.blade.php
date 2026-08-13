<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/js/app.js'])

    <title>HiTechShop - Eco Login</title>
</head>

<body class="login-page">

<div id="leaf-container"></div>

<div class="login-wrapper">
    <div class="login-container">

        <!-- HEADER -->
        <div class="text-center mb-4">
            <div class="logo mb-2 fs-2">🌱</div>
            <h2 class="fw-bold text-success">HITPack</h2>
            <p class="text-warning fw-semibold small tracking-wide text-uppercase">
                Eco-Conscious Technology
            </p>
        </div>

        <!-- GLOBAL SESSIONS ALERTS -->
        @if(session('success'))
            <div class="alert alert-success text-center small py-2 mb-3">
                {{ session('success') }}
            </div>
        @endif

        <!-- Catch-all for failed authentication attempts sent back from your AuthController -->
        <!-- Fixed: Shows if the email key has an error, but password field passed initial presence validation -->
        @if($errors->has('email') && !$errors->has('password'))
            <div class="alert alert-danger text-center small py-2 mb-3">
                {{ $errors->first('email') }}
            </div>
        @endif
        
        <!-- LOGIN FORM -->
        <form action="{{ route('login.submit') }}" method="POST" novalidate>
            @csrf

            <!-- EMAIL -->
            <div class="mb-3">
                <label for="email" class="form-label fw-medium small text-muted">Email Address</label>
                <!-- Improved: Added dynamic form-control border check, adding Bootstrap 'form-control' class back -->
                <input type="email"
                       id="email"
                       name="email"
                       class="form-control @error('email') @if($errors->has('password')) is-invalid @endif @enderror"
                       placeholder="you@example.com"
                       value="{{ old('email') }}"
                       autocomplete="username"
                       required
                       autofocus>

                <!-- Only shows field-specific validation errors (e.g., "The email field is required") -->
                @error('email')
                    @if($errors->has('password'))
                        <div class="invalid-feedback">
                            {{ $message }}
                        </div>
                    @endif
                @enderror
            </div>

            <!-- PASSWORD -->
            <div class="mb-3">
                <label for="password" class="form-label fw-medium small text-muted">Password</label>
                <input type="password"
                       id="password"
                       name="password"
                       class="form-control @error('password') is-invalid @enderror"
                       placeholder="Enter your password"
                       autocomplete="current-password"
                       required>

                @error('password')
                    <div class="invalid-feedback">
                        {{ $message }}
                    </div>
                @enderror
            </div>

            <!-- REMEMBER + FORGOT -->
            <div class="d-flex justify-content-between align-items-center mb-4 small">
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" name="remember" id="remember">
                    <label class="form-check-label text-secondary" for="remember">
                        Remember me
                    </label>
                </div>

                <a href="{{ route('password.request') }}" class="text-decoration-none text-success fw-medium">
                    Forgot Password?
                </a>
            </div>

            <!-- LOGIN BUTTON -->
            <button type="submit" class="btn btn-success w-100 fw-bold py-2.5 shadow-sm">
                Login
            </button>

            <!-- ECO BADGE -->
            <div class="text-center mt-3">
                <span class="badge bg-success-subtle text-success px-3 py-2 fw-normal">
                    Certified Eco-Friendly Platform
                </span>
            </div>

        </form>

        <hr class="my-4 text-muted opacity-25">

        <!-- REGISTER LINK -->
        <p class="text-center mt-3 small text-secondary">
            Don't have an account? 
            <a href="{{ route('register') }}" class="fw-bold text-success text-decoration-none ms-1">
                Sign up here
            </a>
            </br></br>
            <a href="{{ route('homepage') }}" class="text-success text-decoration-none ms-1">
                Browse as Guest
            </a>
        </p>

    </div>
</div>

<!-- Bootstrap JS -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>