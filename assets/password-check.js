(function () {
    'use strict';

    const SWAP = { '@': 'a', '4': 'a', '3': 'e', '1': 'i', '!': 'i', '0': 'o', '5': 's', '$': 's', '7': 't' };

    function core(text) {
        return text.toLowerCase().replace(/^[^\p{L}@$]+|[^\p{L}]+$/gu, '')
            .replace(/[@4310!5$7]/g, (c) => SWAP[c]).replace(/[^\p{L}]+/gu, '');
    }

    function hasName(password, local, domain) {
        const labels = domain.toLowerCase().split('.');
        const plain = password.toLowerCase();
        const bare = core(password);
        return [local.toLowerCase(), labels.length > 1 ? labels[labels.length - 2] : labels[0]].some((name) => {
            const letters = core(name);
            return (name.length >= 4 && (plain.includes(name) || (letters.length >= 4 && bare.includes(letters))))
                || (letters !== '' && bare === letters);
        });
    }

    function isCommon(password, list) {
        const plain = password.toLowerCase();
        return [plain, plain.replace(/[0-9!@#$%^&*()_\-+=.,;:?/]+$/, ''), core(password)].some((form) => form !== '' && list.has(form));
    }

    window.PasswordCheck = {
        list: (text) => new Set(text.split('\n').filter(Boolean)),
        safe: (password, local, domain, list) => password !== '' && !hasName(password, local, domain) && !isCommon(password, list)
    };
})();
