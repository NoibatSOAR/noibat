const cartButton = document.getElementById('shop-cart-open');
const cartDialog = document.getElementById('shop-cart-dialog');

if (cartButton && cartDialog) {
    cartButton.addEventListener('click', () => cartDialog.showModal());
}

const quantity = document.querySelector('#product-quantity');
const quantityTotal = document.querySelector('#product-quantity-total');
if (quantity && quantityTotal) {
    const unitCents = Number(quantity.dataset.unitCents);
    quantity.addEventListener('input', () => {
        const count = quantity.valueAsNumber;
        if (!quantity.validity.valid || !Number.isInteger(count)) {
            quantityTotal.textContent = '—';
            return;
        }
        const cents = unitCents * count;
        const digits = cents % 100 === 0 ? 0 : 2;
        quantityTotal.textContent = new Intl.NumberFormat('ko-KR', {
            minimumFractionDigits: digits,
            maximumFractionDigits: digits,
        }).format(cents / 100) + '원';
    });
}
