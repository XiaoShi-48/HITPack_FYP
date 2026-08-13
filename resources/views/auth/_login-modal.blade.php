<div id="loginModal" class="login-modal-overlay" style="display: none; position: fixed; top:0; left:0; width:100%; height:100%; background: rgba(0,0,0,0.5); z-index: 9999; justify-content: center; align-items: center; backdrop-filter: blur(2px);">
    
    <div class="modal-box" style="background: #fff; padding: 30px; border-radius: 8px; width: 100%; max-width: 400px; box-shadow: 0 4px 15px rgba(0,0,0,0.15); position: relative; margin: 20px;">
        
        <button onclick="closeLoginModal()" style="position: absolute; top: 15px; right: 15px; background: none; border: none; font-size: 22px; cursor: pointer; color: #aaa;">&times;</button>
        
        {{-- HEADER --}}
        <div style="text-align: center; margin-bottom: 20px;">
            <h3 id="modalTitle" style="margin: 10px 0 5px 0; color: #1c3d28;">Ready to Purchase?</h3>
            <p id="modalSubtext" style="font-size: 13px; color: #666; margin: 0;">Please sign in to add items to your cart and check out seamlessly.</p>
        </div>

        {{-- 1. LOGIN VIEW --}}
        <div id="loginFormView">
            <form method="POST" action="{{ route('login') }}">
                @csrf
                <div style="margin-bottom: 15px;">
                    <label style="display: block; font-size: 13px; margin-bottom: 5px; font-weight: 500;">Email Address</label>
                    <input type="email" name="email" required style="width: 100%; padding: 10px; border: 1px solid #ccc; border-radius: 4px; box-sizing: border-box;">
                </div>

                <div style="margin-bottom: 20px;">
                    <label style="display: block; font-size: 13px; margin-bottom: 5px; font-weight: 500;">Password</label>
                    <input type="password" name="password" required style="width: 100%; padding: 10px; border: 1px solid #ccc; border-radius: 4px; box-sizing: border-box;">
                </div>

                <button type="submit" style="width: 100%; background: #1c3d28; color: #fff; padding: 12px; border: none; border-radius: 4px; font-weight: 600; cursor: pointer; margin-bottom: 15px;">
                    Sign In & Add to Cart
                </button>
            </form>
            <div style="text-align: center; font-size: 13px; color: #666;">
                New to HITPack? <a href="javascript:void(0)" onclick="toggleModalView('register')" style="color: #3d6349; font-weight: 600; text-decoration: none;">Create an account</a>
            </div>
        </div>

        {{-- 2. REGISTER VIEW (Hidden by default) --}}
        <div id="registerFormView" style="display: none;">
            <form method="POST" action="{{ route('register') }}">
                @csrf
                <div style="margin-bottom: 12px;">
                    <label style="display: block; font-size: 13px; margin-bottom: 5px; font-weight: 500;">Full Name</label>
                    <input type="text" name="name" required style="width: 100%; padding: 10px; border: 1px solid #ccc; border-radius: 4px; box-sizing: border-box;">
                </div>

                <div style="margin-bottom: 12px;">
                    <label style="display: block; font-size: 13px; margin-bottom: 5px; font-weight: 500;">Email Address</label>
                    <input type="email" name="email" required style="width: 100%; padding: 10px; border: 1px solid #ccc; border-radius: 4px; box-sizing: border-box;">
                </div>

                <div style="margin-bottom: 12px;">
                    <label style="display: block; font-size: 13px; margin-bottom: 5px; font-weight: 500;">Password</label>
                    <input type="password" name="password" required style="width: 100%; padding: 10px; border: 1px solid #ccc; border-radius: 4px; box-sizing: border-box;">
                </div>

                <div style="margin-bottom: 20px;">
                    <label style="display: block; font-size: 13px; margin-bottom: 5px; font-weight: 500;">Confirm Password</label>
                    <input type="password" name="password_confirmation" required style="width: 100%; padding: 10px; border: 1px solid #ccc; border-radius: 4px; box-sizing: border-box;">
                </div>

                <button type="submit" style="width: 100%; background: #3d6349; color: #fff; padding: 12px; border: none; border-radius: 4px; font-weight: 600; cursor: pointer; margin-bottom: 15px;">
                    Register & Continue
                </button>
            </form>
            <div style="text-align: center; font-size: 13px; color: #666;">
                Already have an account? <a href="javascript:void(0)" onclick="toggleModalView('login')" style="color: #1c3d28; font-weight: 600; text-decoration: none;">Sign In</a>
            </div>
        </div>

    </div>
</div>

<script>
    function openLoginModal() {
        // Reset to login view whenever the modal opens
        toggleModalView('login');
        document.getElementById('loginModal').style.display = 'flex';
    }

    function closeLoginModal() {
        document.getElementById('loginModal').style.display = 'none';
    }

    function toggleModalView(view) {
        const loginForm = document.getElementById('loginFormView');
        const registerForm = document.getElementById('registerFormView');
        const title = document.getElementById('modalTitle');
        const subtext = document.getElementById('modalSubtext');

        if (view === 'register') {
            loginForm.style.display = 'none';
            registerForm.style.display = 'block';
            title.textContent = "Create an Account";
            subtext.textContent = "Join HITPack today to finalize your shopping cart and access swift delivery.";
        } else {
            loginForm.style.display = 'block';
            registerForm.style.display = 'none';
            title.textContent = "Ready to Purchase?";
            subtext.textContent = "Please sign in to add items to your cart and check out seamlessly.";
        }
    }
</script>