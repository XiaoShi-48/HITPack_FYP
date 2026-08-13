const modal = document.getElementById('productModal');

window.openModal = function (mode, el = null) {
    const createForm = document.getElementById('createForm');
    const editForm   = document.getElementById('editForm');
    const title      = document.getElementById('modalTitle');

    if (mode === 'create') {
        title.textContent = 'Add Product';
        createForm.style.display = 'flex';
        editForm.style.display = 'none';
        editForm.action = '';
    } else {
        const product = JSON.parse(el.dataset.product);
        editForm.action = `/admin/products/${el.dataset.id}`;

        title.textContent = 'Edit Product';
        createForm.style.display = 'none';
        editForm.style.display = 'flex';

        document.getElementById('edit_name').value = product.name;
        document.getElementById('edit_code').value = product.code;
        document.getElementById('edit_category').value = product.category;
        document.getElementById('edit_description').value = product.description ?? '';
        document.getElementById('edit_price').value = product.price;
        document.getElementById('edit_pcs_per_ctn').value = product.pcs_per_ctn;
        document.getElementById('edit_stock_quantity').value = product.stock_quantity;
    }

    modal.style.display = 'flex';
    document.body.style.overflow = 'hidden';
};

window.closeModal = function () {
    modal.style.display = 'none';
    document.body.style.overflow = '';
};

modal.addEventListener('click', e => {
    if (e.target === modal) closeModal();
});

document.addEventListener('keydown', e => {
    if (e.key === 'Escape') closeModal();
});

// number validation
document.addEventListener('input', e => {
    if (e.target.type !== 'number') return;

    let min = 1;
    if (e.target.name === 'price') min = 0.01;
    if (e.target.name === 'stock_quantity') min = 0;

    if (parseFloat(e.target.value) < min) {
        e.target.value = min;
    }
});

// block decimals
document.querySelectorAll(
    'input[name="stock_quantity"], input[name="pcs_per_ctn"]'
).forEach(input => {
    input.addEventListener('keydown', e => {
        if (e.key === '.' || e.key === ',') e.preventDefault();
    });
});