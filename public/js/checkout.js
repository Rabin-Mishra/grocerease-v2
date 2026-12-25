document.addEventListener('DOMContentLoaded', function() {
    // Address toggle logic
    const addressRadios = document.querySelectorAll('input[name="address_id"]');
    const newAddressForm = document.getElementById('new-address-form');
    
    addressRadios.forEach(radio => {
        radio.addEventListener('change', function() {
            if (this.value === 'new') {
                newAddressForm.classList.remove('d-none');
            } else {
                newAddressForm.classList.add('d-none');
            }
        });
    });

    // Payment method style logic
    const paymentRadios = document.querySelectorAll('input[name="payment_method"]');
    paymentRadios.forEach(radio => {
        radio.addEventListener('change', function() {
            document.querySelectorAll('.payment-method-card').forEach(card => {
                card.classList.remove('border-success', 'bg-success-subtle');
            });
            this.closest('.payment-method-card').classList.add('border-success', 'bg-success-subtle');
        });
        // Initial set
        if(radio.checked) {
            radio.closest('.payment-method-card').classList.add('border-success', 'bg-success-subtle');
        }
    });
});
