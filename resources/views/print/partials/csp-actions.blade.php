{{--
    Botones de la barra de impresión sin `onclick` en línea (§D-2): una CSP con nonce bloquea
    los manejadores en atributo. Cada botón lleva `data-print-action="print|close"`.
--}}
<script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
document.addEventListener('click', (e) => {
    const b = e.target.closest('[data-print-action]');
    if (!b || b.disabled) return;
    if (b.dataset.printAction === 'print') window.print();
    else if (b.dataset.printAction === 'close') window.close();
});
</script>
