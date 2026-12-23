(function () {
    'use strict';

    // This plugin's shared table behavior must not affect native GLPI pages.
    if (window.location.pathname.indexOf('/plugins/departmentassets/') === -1) return;

    var storagePrefix = 'departmentassets:table-widths:';

    function tableKey(table) {
        var page = window.location.pathname;
        var id = table.id || table.getAttribute('data-width-key') || '';
        var tables = Array.prototype.slice.call(document.querySelectorAll('table'));
        return storagePrefix + page + ':' + (id || String(tables.indexOf(table)));
    }

    function readWidths(key) {
        try {
            var value = window.localStorage.getItem(key);
            return value ? JSON.parse(value) : null;
        } catch (e) {
            return null;
        }
    }

    function saveWidths(table, key) {
        var widths = Array.prototype.map.call(table.querySelectorAll('thead tr:first-child th'), function (th) {
            return Math.round(th.getBoundingClientRect().width);
        });
        try { window.localStorage.setItem(key, JSON.stringify(widths)); } catch (e) {}
    }

    function initializeTable(table) {
        if (table.dataset.departmentassetsResizable === '1' || !table.querySelector('thead tr:first-child')) return;
        var headerRow = table.querySelector('thead tr:first-child');
        var headers = Array.prototype.slice.call(headerRow.children).filter(function (cell) {
            return cell.tagName === 'TH';
        });
        if (!headers.length) return;

        table.dataset.departmentassetsResizable = '1';
        table.style.tableLayout = 'fixed';
        table.style.width = table.style.width || 'max-content';
        table.style.minWidth = table.style.minWidth || '100%';

        var key = tableKey(table);
        var saved = readWidths(key);
        var colgroup = table.querySelector('colgroup');
        headers.forEach(function (th, index) {
            th.style.position = 'relative';
            var column = colgroup && colgroup.children[index];
            if (saved && saved[index] >= 48) {
                th.style.width = saved[index] + 'px';
                if (column) column.style.width = saved[index] + 'px';
            }
            var handle = document.createElement('span');
            handle.className = 'departmentassets-column-resize-handle';
            handle.setAttribute('aria-hidden', 'true');
            th.appendChild(handle);

            handle.addEventListener('pointerdown', function (event) {
                if (event.button !== 0) return;
                event.preventDefault();
                var startX = event.clientX;
                var startWidth = th.getBoundingClientRect().width;
                var minWidth = 56;
                var col = column;
                document.body.classList.add('departmentassets-column-resizing');

                function move(moveEvent) {
                    var nextWidth = Math.max(minWidth, Math.round(startWidth + moveEvent.clientX - startX));
                    th.style.width = nextWidth + 'px';
                    if (col) col.style.width = nextWidth + 'px';
                }
                function finish() {
                    document.removeEventListener('pointermove', move);
                    document.removeEventListener('pointerup', finish);
                    document.removeEventListener('pointercancel', finish);
                    document.body.classList.remove('departmentassets-column-resizing');
                    saveWidths(table, key);
                }
                document.addEventListener('pointermove', move);
                document.addEventListener('pointerup', finish);
                document.addEventListener('pointercancel', finish);
            });
        });
    }

    function initializeAll() {
        document.querySelectorAll('table').forEach(initializeTable);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initializeAll);
    } else {
        initializeAll();
    }
})();
