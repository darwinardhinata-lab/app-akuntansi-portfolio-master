<script>
    (() => {
        const url = @js(route('helper.index'));
        const navLabel = [...document.querySelectorAll('aside a[href]')]
            .find(link => link.href === url)?.querySelector('.nav-text');
        if (navLabel) navLabel.textContent = @js(__('vendor_customer.title'));
    })();
</script>
