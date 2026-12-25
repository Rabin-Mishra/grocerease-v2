// Shared by the storefront and admin layouts. Inline scripts and on* attributes are
// blocked by the Content-Security-Policy, so behaviour is attached through data-*.

// <form data-confirm="Question?"> asks before submitting.
document.addEventListener('submit', function (event) {
    const question = event.target.dataset.confirm;

    if (question && !window.confirm(question)) {
        event.preventDefault();
    }
});

// <div data-main-image="url"> swaps the large product image.
document.addEventListener('click', function (event) {
    const thumbnail = event.target.closest('[data-main-image]');

    if (thumbnail) {
        document.getElementById('mainImage').src = thumbnail.dataset.mainImage;
    }
});
