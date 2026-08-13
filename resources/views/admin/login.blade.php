<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/js/app.js'])

    <title>HiTechShop - Admin Portal</title>
</head>

<body class="login-page">

<div id="leaf-container"></div>

<div class="login-wrapper">
    <div class="login-container">

        <!-- HEADER -->
        <div class="text-center mb-4">
            <h2 class="fw-bold text-dark">HITPack Admin</h2>
            <p class="text-secondary fw-semibold small text-uppercase">
                Management Portal
            </p>
        </div>

        <!-- ALERTS FOR AUTHENTICATION ERRORS -->
        @if($errors->has('email') && !$errors->has('password'))
            <!-- Catch-all for general login/unauthorized messages sent back from the controller -->
            <div class="alert alert-danger text-center small">
                {{ $errors->first('email') }}
            </div>
        @endif

        @if(session('success'))
            <div class="alert alert-success text-center small">
                {{ session('success') }}
            </div>
        @endif
        
        <!-- LOGIN FORM -->
        <form action="{{ route('admin.login.submit') }}" method="POST" novalidate>
            @csrf

            <!-- EMAIL -->
            <div class="mb-3">
                <label class="form-label">Admin Email Address</label>
                <input type="email"
                       name="email"
                       class="form-control @error('email') is-invalid @enderror"
                       placeholder="admin@example.com"
                       value="{{ old('email') }}"
                       required
                       autofocus>

                @if($errors->has('email') && $errors->has('password'))
                    <div class="invalid-feedback">
                        {{ $errors->first('email') }}
                    </div>
                @endif
            </div>

            <!-- PASSWORD -->
            <div class="mb-3">
                <label class="form-label">Password</label>
                <input type="password"
                       name="password"
                       class="form-control @error('password') is-invalid @enderror"
                       placeholder="Enter your password"
                       required>

                @error('password')
                    <div class="invalid-feedback">
                        {{ $message }}
                    </div>
                @enderror
            </div>

            <!-- LOGIN BUTTON -->
            <button type="submit" class="btn btn-dark w-100 fw-bold py-2">
                Login
            </button>

            <!-- SECURITY BADGE -->
            <div class="text-center mt-3">
                <span class="badge bg-secondary-subtle text-secondary">
                    Authorized Personnel Only
                </span>
            </div>

        </form>
    </div>
</div>

<!-- Bootstrap JS -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>