<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <title>HiTechShop - Eco Register</title>
</head>

<body class="login-page">
    
    <div id="leaf-container"></div>

    <div class="login-wrapper">
        
        <div class="login-container">

            <div class="text-center mb-4">
                <h2 class="fw-bold text-success">HITPack</h2>
                <p class="text-warning fw-semibold small">ECO-CONSCIOUS TECHNOLOGY</p>
            </div>

            <form action="{{ route('register') }}" method="POST" novalidate>
                @csrf

                <div class="mb-3">
                    <label class="form-label">Name</label>
                    <input type="text" name="name" class="form-control @error('name') is-invalid @enderror" placeholder="Your Name" value="{{ old('name') }}" required>
                    @error('name') <div class="invalid-feedback">{{ $message }}</div> @enderror
                </div>

                <div class="mb-3">
                    <label class="form-label">Email Address</label>
                    <input type="email" name="email" class="form-control @error('email') is-invalid @enderror" placeholder="you@example.com" value="{{ old('email') }}" required>
                    @error('email') <div class="invalid-feedback">{{ $message }}</div> @enderror
                </div>

                <div class="mb-3">
                    <label class="form-label">Password</label>
                    <input type="password" name="password" class="form-control @error('password') is-invalid @enderror" placeholder="Enter your password" required>
                    @error('password') <div class="invalid-feedback">{{ $message }}</div> @enderror
                </div>

                <div class="mb-3">
                    <label class="form-label">Confirm Password</label>
                    <input type="password" name="password_confirmation" class="form-control" placeholder="Confirm your password" required>
                </div>

                <button type="submit" class="btn btn-success w-100 mt-2 fw-bold py-2">Register</button>

                <div class="text-center mt-3 mb-2">
                    <span class="badge bg-success-subtle text-success">Certified Eco-Friendly Platform</span>
                </div>
            </form>

            <p class="text-center mt-4 small">
                Already have an account? 
                <a href="{{ route('login') }}" class="fw-bold text-warning text-decoration-none">Login here</a>
            </p>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>