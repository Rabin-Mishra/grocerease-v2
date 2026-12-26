document.addEventListener('DOMContentLoaded', function () {
    const form = document.getElementById('esewa-form');

    // In demo mode the customer first reads the sandbox login and then clicks.
    if (!('autoSubmit' in form.dataset)) {
        return;
    }

    setTimeout(function () {
        form.submit();
    }, 1000);

    setTimeout(function () {
        document.getElementById('manual-btn').style.display = 'inline-block';
    }, 3000);
});
