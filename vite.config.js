import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        laravel({
            input: [
                // Global entries
                'resources/css/app.css', 
                'resources/js/app.js',

                // Page-specific CSS files
                'resources/css/home.css',
                'resources/css/orders.css',
                'resources/css/admin.css',
                'resources/css/cart.css',
                'resources/css/chat.css',
                'resources/css/checkout-review.css',
                'resources/css/footer.css',
                'resources/css/login.css',
                'resources/css/navigation.css',
                'resources/css/productDetail.css',
                'resources/css/products.css',
                'resources/css/profile.css',

                // Page-specific JS files
                'resources/js/home.js',
                'resources/js/admin/products.js',
            ],
            refresh: true,
        }),
        tailwindcss(),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});