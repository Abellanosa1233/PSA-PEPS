const coePhoneUpload = document.querySelector('[data-coe-phone-upload]');
const coeUploadStatus = coePhoneUpload.querySelector('[data-coe-upload-status]');
const coeUploadLimit = Number(coePhoneUpload.dataset.maxMegabytes);
coePhoneUpload.addEventListener('change', (event) => {
    const file = event.target.files?.[0];
    if (!file) return;
    if (file.size > coeUploadLimit * 1024 * 1024) {
        event.target.value = '';
        coeUploadStatus.textContent = 'Choose a file up to ' + coeUploadLimit + ' MB.';
        return;
    }
    coePhoneUpload.requestSubmit?.();
});
coePhoneUpload.addEventListener('submit', () => {
    coeUploadStatus.textContent = 'Attaching…';
    coePhoneUpload.querySelector('button[type="submit"]').disabled = true;
});
