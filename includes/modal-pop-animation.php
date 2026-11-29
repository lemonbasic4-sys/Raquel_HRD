<style>
@keyframes modalPopEnter {
    from { opacity: 0; transform: translateY(60px) scale(.9); }
    to { opacity: 1; transform: translateY(0) scale(1); }
}
@keyframes modalPopFade {
    from { opacity: 0; }
    to { opacity: 1; }
}
.pop-animated-modal .modal-content.pop-await { opacity: 0; }
.pop-animated-modal .modal-content.pop-enter {
    animation: modalPopEnter .65s cubic-bezier(.16, 1, .3, 1) both;
}
@media (prefers-reduced-motion: reduce) {
    .pop-animated-modal .modal-content.pop-enter {
        animation: modalPopFade .3s ease-out both;
    }
}
</style>
<script>
document.querySelectorAll('.pop-animated-modal').forEach(modal => {
    const content = modal.querySelector('.modal-content');
    if (!content) return;
    modal.addEventListener('show.bs.modal', () => {
        content.classList.remove('pop-enter');
        content.classList.add('pop-await');
    });
    modal.addEventListener('shown.bs.modal', () => {
        content.classList.remove('pop-await');
        void content.offsetWidth;
        content.classList.add('pop-enter');
    });
    modal.addEventListener('hidden.bs.modal', () => {
        content.classList.remove('pop-await', 'pop-enter');
    });
});
</script>
