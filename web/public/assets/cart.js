const cartForm = document.querySelector('#shop-cart-form');
const cartItems = Array.from(cartForm.querySelectorAll('[data-unit-cents]'), (row) => ({
    unitCents: Number(row.dataset.unitCents),
    checkbox: row.querySelector('input[type="checkbox"]'),
    quantity: row.querySelector('input[type="number"]'),
    subtotal: row.querySelector('[data-cart-subtotal]'),
    stockWarning: row.querySelector('[data-cart-stock-warning]'),
}));
const cartTotal = cartForm.querySelector('#shop-cart-total');
const totalQuantity = cartForm.querySelector('#shop-cart-quantity');
const cartCheckout = cartForm.querySelector('#shop-cart-checkout');
const cartValidation = cartForm.querySelector('#shop-cart-validation');
const selectAll = cartForm.querySelector('#shop-cart-select-all');
const clearAll = cartForm.querySelector('#shop-cart-clear-all');
const wholeWon = new Intl.NumberFormat('ko-KR');
const decimalWon = new Intl.NumberFormat('ko-KR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

function displayCartAmount(cents) {
    const formatter = cents % 100 === 0 ? wholeWon : decimalWon;
    return formatter.format(cents / 100) + '원';
}

function updateCartAmount() {
    let totalCents = 0;
    let count = 0;
    let quantitySum = 0;
    let invalidSelection = false;
    for (const item of cartItems) {
        const quantity = item.quantity.valueAsNumber;
        const valid = item.quantity.validity.valid && Number.isInteger(quantity) && quantity >= 1;
        const cents = valid ? item.unitCents * quantity : 0;
        item.subtotal.textContent = valid ? displayCartAmount(cents) : '—';
        item.stockWarning.hidden = Number(item.quantity.max) >= 1 && !item.quantity.validity.rangeOverflow;
        if (item.checkbox.checked) {
            totalCents += cents;
            count++;
            quantitySum += valid ? quantity : 0;
            invalidSelection ||= !valid;
        }
    }
    cartTotal.textContent = displayCartAmount(totalCents);
    totalQuantity.textContent = quantitySum + '개';
    cartCheckout.disabled = count === 0 || invalidSelection;
    cartValidation.hidden = !invalidSelection;
    selectAll.disabled = count === cartItems.length;
    clearAll.disabled = count === 0;
}

function setCartSelection(checked) {
    for (const item of cartItems) {
        item.checkbox.checked = checked;
    }
    updateCartAmount();
}

selectAll.addEventListener('click', () => setCartSelection(true));
clearAll.addEventListener('click', () => setCartSelection(false));
cartForm.addEventListener('input', updateCartAmount);
cartForm.addEventListener('change', updateCartAmount);
updateCartAmount();
