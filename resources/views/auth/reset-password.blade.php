<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/js/app.js'])

    <title>HiTechShop - Reset Password</title>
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

        @error('email')
            <div class="alert alert-danger text-center small py-2 mb-3">
                {{ $message }}
            </div>
        @enderror

        <form action="{{ route('password.update') }}" method="POST" novalidate>
            @csrf

            <input type="hidden" name="token" value="{{ $token }}">

            <div class="mb-3">
                <label for="email" class="form-label fw-medium small text-muted">Email Address</label>
                <input type="email"
                       id="email"
                       name="email"
                       class="form-control"
                       placeholder="you@example.com"
                       value="{{ old('email', $email) }}"
                       autocomplete="username"
                       required
                       autofocus>
            </div>

            <div class="mb-3">
                <label for="password" class="form-label fw-medium small text-muted">New Password</label>
                <input type="password"
                       id="password"
                       name="password"
                       class="form-control @error('password') is-invalid @enderror"
                       placeholder="At least 8 characters"
                       autocomplete="new-password"
                       required>
                @error('password')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
            </div>

            <div class="mb-4">
                <label for="password_confirmation" class="form-label fw-medium small text-muted">Confirm New Password</label>
                <input type="password"
                       id="password_confirmation"
                       name="password_confirmation"
                       class="form-control"
                       placeholder="Re-enter new password"
                       autocomplete="new-password"
                       required>
            </div>

            <button type="submit" class="btn btn-success w-100 fw-bold py-2.5 shadow-sm">
                Reset Password
            </button>
        </form>

    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>
