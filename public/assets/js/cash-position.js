/* Simpan Pinjam Adem_Ayem — formulir "Tunai dan Rekening": saat satu kolom diisi, kolom lain terisi sisa Kas tersedia
   (selama belum diketik sendiri), dan jumlah keduanya ditampilkan. Hanya bantuan mengisi; server tidak bergantung padanya.
   Tanpa dependensi, tanpa inline script (CSP). */
(function () {
    'use strict';

    var form = document.querySelector('form[data-cash-split]');
    if (!form) { return; }
    var book = parseInt(form.getAttribute('data-book'), 10) || 0;
    var cash = form.querySelector('input[name="cash"]');
    var bank = form.querySelector('input[name="bank"]');
    var info = form.querySelector('[data-cash-total]');
    var auto = null;   // kolom yang isinya sedang diisikan otomatis

    function digits(input) {
        return input.value.replace(/\D+/g, '');
    }

    function group(n) {
        return String(n).replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    }

    function total() {
        if (digits(cash) === '' && digits(bank) === '') { info.hidden = true; return; }
        var sum = Number(digits(cash)) + Number(digits(bank));
        var gap = sum - book;
        info.textContent = 'Jumlah Rp ' + group(sum) + (gap === 0
            ? ', cocok dengan Kas tersedia.'
            : ', ' + (gap > 0 ? 'lebih' : 'kurang') + ' Rp ' + group(Math.abs(gap)) + ' dari Kas tersedia.');
        info.hidden = false;
    }

    function follow(typed, other) {
        if (auto === typed) { auto = null; }
        if (other === auto || digits(other) === '') {
            var rest = book - Number(digits(typed));
            other.value = digits(typed) === '' || rest < 0 ? '' : group(rest);
            auto = other.value === '' ? null : other;
        }
        total();
    }

    cash.addEventListener('input', function () { follow(cash, bank); });
    bank.addEventListener('input', function () { follow(bank, cash); });
    total();
})();
