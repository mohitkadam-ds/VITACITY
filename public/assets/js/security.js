(function () {
    if (typeof window.vitacityEscapeHtml !== 'function') {
        const replacements = {
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#39;'
        };
        window.vitacityEscapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (character) => replacements[character]);
    }
})();