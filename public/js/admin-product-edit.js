document.getElementById('image-upload').addEventListener('change', function(e) {
    const previewContainer = document.getElementById('image-preview');
    previewContainer.innerHTML = '';
    
    for (let i = 0; i < this.files.length; i++) {
        const file = this.files[i];
        if (!file.type.match('image.*')) continue;

        const reader = new FileReader();
        reader.onload = (function(theFile) {
            return function(e) {
                const imgWrap = document.createElement('div');
                imgWrap.className = 'border rounded p-1 bg-white';
                imgWrap.style.width = '70px';
                imgWrap.style.height = '70px';

                const img = document.createElement('img');
                img.src = e.target.result;
                img.style.width = '100%';
                img.style.height = '100%';
                img.style.objectFit = 'contain';
                
                imgWrap.appendChild(img);
                previewContainer.appendChild(imgWrap);
            };
        })(file);
        reader.readAsDataURL(file);
    }
});
