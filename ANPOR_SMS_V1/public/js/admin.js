(function () {
    var navToggle = document.querySelector('[data-nav-toggle]');
    var sidebar = document.getElementById('sidebar');

    if (navToggle && sidebar) {
        var drawerViewport = window.matchMedia('(max-width: 800px), (max-width: 1100px) and (max-height: 500px) and (orientation: landscape)');

        function setDrawerOpen(open) {
            sidebar.classList.toggle('open', open);
            navToggle.setAttribute('aria-expanded', String(open));
        }

        navToggle.addEventListener('click', function () {
            var open = !sidebar.classList.contains('open');
            setDrawerOpen(open);
            var firstLink = sidebar.querySelector('nav a[href]');
            if (open && firstLink) firstLink.focus({ preventScroll: true });
        });

        document.addEventListener('click', function (event) {
            if (sidebar.classList.contains('open') && !sidebar.contains(event.target) && !navToggle.contains(event.target)) {
                setDrawerOpen(false);
            }
        });

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && sidebar.classList.contains('open')) {
                setDrawerOpen(false);
                navToggle.focus();
            }
        });

        drawerViewport.addEventListener('change', function () { setDrawerOpen(false); });
    }

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement)) {
            return;
        }
        var message = form.getAttribute('data-confirm');
        if (message && !form.getAttribute('data-confirmed')) {
            event.preventDefault();
            if (window.confirm(message)) {
                form.setAttribute('data-confirmed', '1');
                form.submit();
            }
            return;
        }
        var button = form.querySelector('[type="submit"]');
        if (button && !button.disabled) {
            window.setTimeout(function () {
                button.disabled = true;
                button.textContent = 'Please wait...';
            }, 0);
        }
    });

    var branch = document.querySelector('[data-locations]');
    if (branch) {
        var location = document.querySelector('[data-screens]');
        var screen = document.getElementById('screen_id');
        var screens = document.getElementById('screen_ids');

        function fill(select, rows, selected, label) {
            if (!select) {
                return;
            }
            var current = selected || select.value;
            select.innerHTML = '';
            var empty = document.createElement('option');
            empty.value = '';
            empty.textContent = label;
            select.appendChild(empty);
            rows.forEach(function (row) {
                var option = document.createElement('option');
                option.value = row.id;
                option.textContent = row.location_name
                    ? row.location_name + ' (' + row.location_code + ')'
                    : row.screen_code + ' — ' + row.screen_name;
                if (String(row.id) === String(current)) {
                    option.selected = true;
                }
                select.appendChild(option);
            });
        }

        function loadLocations(selected) {
            var id = branch.value;
            if (!id) {
                fill(location, [], '', 'Select a location');
                fill(screen, [], '', 'Select a screen');
                fill(screens, [], '', 'Select screens');
                return;
            }
            fetch(branch.getAttribute('data-locations') + '?branch_id=' + encodeURIComponent(id), {
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
            }).then(function (response) { return response.json(); }).then(function (rows) {
                if (!location) {
                    return;
                }
                fill(location, rows, selected || location.getAttribute('data-selected'), 'Select a location');
                loadScreens(screen ? screen.getAttribute('data-selected') : '');
            }).catch(function () {});
        }

        function loadScreens(selected) {
            if (!branch.value || !location) {
                return;
            }
            var url = location.getAttribute('data-screens') + '?branch_id=' + encodeURIComponent(branch.value);
            if (location.value) {
                url += '&location_id=' + encodeURIComponent(location.value);
            }
            fetch(url, { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
                .then(function (response) { return response.json(); })
                .then(function (rows) {
                    fill(screen, rows, selected, 'Select a screen');
                    if (screens) {
                        screens.innerHTML = '';
                        var chosen = (screens.getAttribute('data-selected') || '').split(',');
                        rows.forEach(function (row) {
                            var option = document.createElement('option');
                            option.value = row.id;
                            option.textContent = row.screen_code + ' — ' + row.screen_name;
                            if (chosen.indexOf(String(row.id)) !== -1) {
                                option.selected = true;
                            }
                            screens.appendChild(option);
                        });
                    }
                });
        }

        branch.addEventListener('change', function () { loadLocations(''); });
        if (location) {
            location.addEventListener('change', function () { loadScreens(''); });
        }
        if (branch.value) {
            loadLocations(location ? location.getAttribute('data-selected') : '');
        }
    }

    document.querySelectorAll('[data-scope]').forEach(function (input) {
        input.addEventListener('change', syncScope);
    });
    syncScope();

    function syncScope() {
        var selected = document.querySelector('[data-scope]:checked');
        if (!selected) {
            return;
        }
        var scope = selected.value;
        toggleField('field-location', scope !== 'branch');
        toggleField('field-screen', scope === 'screen');
        toggleField('field-screens', scope === 'screens');
    }

    function toggleField(id, show) {
        var node = document.getElementById(id);
        if (node) {
            node.hidden = !show;
        }
    }

    var list = document.getElementById('playlist-items');
    if (list) {
        var dragged = null;
        list.querySelectorAll('li').forEach(function (item) {
            item.addEventListener('dragstart', function () {
                dragged = item;
                item.classList.add('dragging');
            });
            item.addEventListener('dragend', function () {
                item.classList.remove('dragging');
                saveOrder();
            });
            item.addEventListener('dragover', function (event) {
                event.preventDefault();
                if (!dragged || dragged === item) {
                    return;
                }
                var bounds = item.getBoundingClientRect();
                var after = event.clientY > bounds.top + bounds.height / 2;
                list.insertBefore(dragged, after ? item.nextSibling : item);
            });
        });

        list.querySelectorAll('[data-move]').forEach(function (button) {
            button.addEventListener('click', function () {
                var item = button.closest('li');
                if (button.getAttribute('data-move') === 'up' && item.previousElementSibling) {
                    list.insertBefore(item, item.previousElementSibling);
                }
                if (button.getAttribute('data-move') === 'down' && item.nextElementSibling) {
                    list.insertBefore(item.nextElementSibling, item);
                }
                saveOrder();
            });
        });

        function saveOrder() {
            var order = [];
            Array.prototype.forEach.call(list.querySelectorAll('li'), function (item) {
                var id = item.getAttribute('data-id');
                if (id) {
                    order.push(id);
                }
            });
            if (!order.length) {
                return;
            }
            var token = document.querySelector('meta[name="csrf-token"]');
            fetch(list.getAttribute('data-reorder'), {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': token ? token.content : ''
                },
                body: JSON.stringify({ order: order })
            });
        }
    }
})();

(function () {
    function arm(video) {
        var source = video.getAttribute('data-src');
        if (!source || video.getAttribute('src')) {
            return;
        }
        video.preload = 'metadata';
        video.src = source;
    }

    var videos = document.querySelectorAll('video[data-src]');
    if (!videos.length) {
        return;
    }

    if (!('IntersectionObserver' in window)) {
        Array.prototype.forEach.call(videos, arm);
        return;
    }

    var observer = new IntersectionObserver(function (entries) {
        entries.forEach(function (entry) {
            if (!entry.isIntersecting) {
                return;
            }
            arm(entry.target);
            observer.unobserve(entry.target);
        });
    }, { rootMargin: '80px' });

    Array.prototype.forEach.call(videos, function (video) {
        observer.observe(video);
    });
})();
