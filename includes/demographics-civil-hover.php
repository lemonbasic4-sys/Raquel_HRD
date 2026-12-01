<style>
.civil-names-tooltip { --bs-tooltip-max-width:340px; }
.civil-names-tooltip .tooltip-inner { max-height:240px; overflow-y:auto; text-align:left; line-height:1.5; }
.demo-hbar-row[data-bs-toggle="tooltip"] { cursor:help; border-radius:6px; }
.demo-hbar-row[data-bs-toggle="tooltip"]:hover,
.demo-hbar-row[data-bs-toggle="tooltip"]:focus-visible { background:#f2f7ed; outline:2px solid #b8d3a8; outline-offset:2px; }
</style>
<script>
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('.demo-hbar-row[data-bs-toggle="tooltip"]').forEach(row => {
        bootstrap.Tooltip.getOrCreateInstance(row, { container: 'body', trigger: 'hover focus click', delay: { show: 100, hide: 0 } });
    });
});
</script>
