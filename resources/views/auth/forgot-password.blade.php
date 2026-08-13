<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/js/app.js'])

    <title>HiTechShop - Forgot Password</title>
</head>

<body class="login-page">

<div id="leaf-container"></div>

<div class="login-wrapper">
    <div class="login-container">

        <div class="text-center mb-4">
            <div class="logo mb-2 fs-2">🌱</div>
            <h2 class="fw-bold text-success">HITPack</h2>
            <p class="text-warning fw-semibold small tracking-wide text-uppercase">
                Eco-Conscious Technology
            </p>
        </div>

        <p class="text-center text-secondary small mb-4">
            Enter your email address and we'll send you a link to reset your password.
        </p>

        @if(session('success'))
            <div class="alert alert-success text-center small py-2 mb-3">
                {{ session('success') }}
            </div>
        @endif

        @error('email')
            <div class="alert alert-danger text-center small py-2 mb-3">
                {{ $message }}
            </div>
        @enderror

        <form action="{{ route('password.email') }}" method="POST" novalidate>
            @csrf

            <div class="mb-3">
                <label for="email" class="form-label fw-medium small text-muted">Email Address</label>
                <input type="email"
                       id="email"
                       name="email"
                       class="form-control"
                       placeholder="you@example.com"
                       value="{{ old('email') }}"
                       autocomplete="username"
                       required
                       autofocus>
            </div>

            <button type="submit" class="btn btn-success w-100 fw-bold py-2.5 shadow-sm">
                Send Reset Link
            </button>
        </form>

        <hr class="my-4 text-muted opacity-25">

        <p class="text-center mt-3 small text-secondary">
            <a href="{{ route('login') }}" class="fw-bold text-success text-decoration-none">
                Back to Login
            </a>
        </p>

    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>
