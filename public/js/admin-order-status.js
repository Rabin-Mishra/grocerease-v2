document.getElementById('update-status-btn').addEventListener('click', function() {
    const select = document.getElementById('order-status-select');
    const orderId = select.dataset.orderId;
    const newStatus = select.value;
    const btn = this;
    const alertBox = document.getElementById('status-alert');
    
    btn.disabled = true;
    btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Updating...';
    alertBox.className = 'alert d-none small';

    fetch(`/admin/orders/${orderId}/status`, {
        method: 'PATCH',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': select.dataset.csrf,
            'Accept': 'application/json'
        },
        body: JSON.stringify({ status: newStatus })
    })
    .then(response => response.json())
    .then(data => {
        alertBox.classList.remove('d-none');
        if (data.success) {
            alertBox.classList.add('alert-success');
            alertBox.innerHTML = '<i class="fa-solid fa-check-circle me-1"></i> ' + data.message;
        } else {
            alertBox.classList.add('alert-danger');
            alertBox.innerHTML = '<i class="fa-solid fa-triangle-exclamation me-1"></i> ' + (data.message || 'Error occurred.');
            // reload to reset dropdown if invalid
            setTimeout(() => window.location.reload(), 2000);
        }
    })
    .catch(error => {
        alertBox.classList.remove('d-none');
        alertBox.classList.add('alert-danger');
        alertBox.innerHTML = '<i class="fa-solid fa-triangle-exclamation me-1"></i> Network error occurred.';
    })
    .finally(() => {
        btn.disabled = false;
        btn.innerHTML = 'Update Status';
    });
});
