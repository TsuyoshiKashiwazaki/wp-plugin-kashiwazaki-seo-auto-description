/**
 * 「？」の説明が画面の右にはみ出すときは、はみ出す分だけ左へ寄せて出す。
 */
(function () {
    'use strict';

    function place(target) {
        var tip = (target && target.closest) ? target.closest('.ksad-tip') : null;
        var text = tip ? tip.querySelector('.ksad-tip-text') : null;

        if (!text) {
            return;
        }

        text.style.removeProperty('--ksad-tip-shift');

        var rect = text.getBoundingClientRect();
        var over = Math.ceil(rect.right - (document.documentElement.clientWidth - 8));

        if (rect.width > 0 && over > 0) {
            text.style.setProperty('--ksad-tip-shift', over + 'px');
        }
    }

    document.addEventListener('mouseover', function (event) {
        place(event.target);
    });
    document.addEventListener('focusin', function (event) {
        place(event.target);
    });
})();
