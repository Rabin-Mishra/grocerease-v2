document.getElementById('image-upload').addEventListener('change', function(e) {
    const previewContainer = document.getElementById('image-preview');
    previewContainer.innerHTML = '';
    
    if (this.files.length > 4) {
        alert('You can only upload a maximum of 4 images.');
        this.value = '';
        return;
    }

    for (let i = 0; i < this.files.length; i++) {
        const file = this.files[i];
        if (!file.type.match('image.*')) continue;

        const reader = new FileReader();
        reader.onload = (function(theFile, index) {
            return function(e) {
                const imgWrap = document.createElement('div');
                imgWrap.className = 'position-relative border rounded p-1 bg-white';
                imgWrap.style.width = '70px';
                imgWrap.style.height = '70px';
                
                if (index === 0) {
                    const badge = document.createElement('span');
                    badge.className = 'badge bg-success position-absolute top-0 start-50 translate-middle-x';
                    badge.style.fontSize = '0.5rem';
                    badge.textContent = 'Primary';
                    imgWrap.appendChild(badge);
                }

                const img = document.createElement('img');
                img.src = e.target.result;
                img.style.width = '100%';
                img.style.height = '100%';
                img.style.objectFit = 'contain';
                
                imgWrap.appendChild(img);
                previewContainer.appendChild(imgWrap);
            };
        })(file, i);
        reader.readAsDataURL(file);
    }
});
