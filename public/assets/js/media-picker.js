/* Общий компонент выбора медиа: обложка, вставка в текст, галерея. */
(function () {
    'use strict';

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (text !== undefined && text !== null) {
            node.textContent = text;
        }
        return node;
    }

    function Picker(modal) {
        this.modal = modal;
        this.mode = 'single';
        this.onSelect = null;
        this.allowNone = false;
        this.fetchUrl = modal.getAttribute('data-fetch-url') || '/admin/media/picker';
        this.uploadUrl = modal.getAttribute('data-upload-url') || '/admin/media/upload';
        this.csrf = modal.getAttribute('data-csrf') || '';

        this.grid = modal.querySelector('[data-picker-grid]');
        this.empty = modal.querySelector('[data-picker-empty]');
        this.status = modal.querySelector('[data-picker-status]');
        this.searchWrap = modal.querySelector('[data-picker-search-wrap]');
        this.search = modal.querySelector('[data-picker-search]');
        this.prev = modal.querySelector('[data-picker-prev]');
        this.next = modal.querySelector('[data-picker-next]');
        this.counter = modal.querySelector('[data-picker-counter]');
        this.none = modal.querySelector('[data-picker-none]');
        this.addButton = modal.querySelector('[data-picker-add]');
        this.upload = modal.querySelector('[data-picker-upload]');

        this.state = { tab: 'recent', page: 1, pages: 1, query: '', items: [] };
        this.selected = {};
        this.selectedOrder = [];
        this.loaded = false;
        this.timer = null;

        this.bind();
    }

    Picker.prototype.bind = function () {
        var self = this;

        this.modal.querySelectorAll('[data-picker-tab]').forEach(function (button) {
            button.addEventListener('click', function () {
                var tab = button.getAttribute('data-picker-tab');
                if (tab === self.state.tab) {
                    return;
                }
                self.state.tab = tab;
                self.state.page = 1;
                self.state.query = '';
                if (self.search) {
                    self.search.value = '';
                }
                self.modal.querySelectorAll('[data-picker-tab]').forEach(function (item) {
                    var isActive = item === button;
                    item.classList.toggle('active', isActive);
                    item.classList.toggle('bg-body-secondary', !isActive);
                });
                if (self.searchWrap) {
                    self.searchWrap.classList.toggle('d-none', tab !== 'all');
                }
                self.load(1);
            });
        });

        if (this.search) {
            this.search.addEventListener('input', function () {
                clearTimeout(self.timer);
                self.timer = setTimeout(function () {
                    self.state.query = self.search.value.trim();
                    self.load(1);
                }, 250);
            });
        }

        if (this.prev) {
            this.prev.addEventListener('click', function () {
                if (self.state.page > 1) {
                    self.load(self.state.page - 1);
                }
            });
        }

        if (this.next) {
            this.next.addEventListener('click', function () {
                if (self.state.page < self.state.pages) {
                    self.load(self.state.page + 1);
                }
            });
        }

        if (this.none) {
            this.none.addEventListener('click', function () {
                self.finish([]);
            });
        }

        if (this.addButton) {
            this.addButton.addEventListener('click', function () {
                self.finish(self.pickedItems());
            });
        }

        if (this.upload) {
            this.upload.addEventListener('change', function () {
                self.uploadFile();
            });
        }

        this.modal.addEventListener('show.bs.modal', function () {
            if (!self.loaded) {
                self.loaded = true;
                self.load(1);
            }
        });
    };

    Picker.prototype.setStatus = function (text) {
        if (!this.status) {
            return;
        }
        this.status.textContent = text || '';
        this.status.classList.toggle('d-none', !text);
    };

    Picker.prototype.pickedItems = function () {
        var self = this;
        return this.selectedOrder
            .map(function (id) { return self.selected[id]; })
            .filter(function (item) { return !!item; });
    };

    Picker.prototype.finish = function (items) {
        var callback = this.onSelect;
        var modal = this.modal;

        if (window.bootstrap && bootstrap.Modal.getInstance(modal)) {
            bootstrap.Modal.getInstance(modal).hide();
        }

        if (typeof callback === 'function') {
            callback(items);
        }
    };

    Picker.prototype.toggle = function (item, tile) {
        if (this.mode === 'single') {
            this.selected = {};
            this.selectedOrder = [];
            this.selected[String(item.id)] = item;
            this.selectedOrder.push(item.id);
            this.finish([item]);
            return;
        }

        var key = String(item.id);
        if (this.selected[key]) {
            delete this.selected[key];
            this.selectedOrder = this.selectedOrder.filter(function (id) {
                return String(id) !== key;
            });
        } else {
            this.selected[key] = item;
            this.selectedOrder.push(item.id);
        }

        tile.classList.toggle('is-selected', !!this.selected[key]);
        this.updateFooter();
    };

    Picker.prototype.updateFooter = function () {
        if (!this.addButton) {
            return;
        }

        if (this.mode !== 'multiple') {
            this.addButton.classList.add('d-none');
            return;
        }

        var one = this.addButton.getAttribute('data-label') || 'Вставить';
        var many = this.addButton.getAttribute('data-label-many') || '{count} · Вставить';

        var count = this.selectedOrder.length;
        this.addButton.classList.remove('d-none');
        this.addButton.disabled = count === 0;
        this.addButton.textContent = count > 0
            ? many.replace('{count}', String(count))
            : one;
    };

    Picker.prototype.tile = function (item) {
        var self = this;
        var button = el('button', 'media-picker-item');
        button.type = 'button';
        button.setAttribute('role', 'listitem');
        button.title = item.name;

        var img = el('img');
        img.src = item.thumb;
        img.alt = item.alt || item.name;
        img.loading = 'lazy';
        button.appendChild(img);

        if (this.selected[String(item.id)]) {
            button.classList.add('is-selected');
        }

        button.addEventListener('click', function () {
            self.toggle(item, button);
        });

        return button;
    };

    Picker.prototype.render = function (data) {
        var self = this;
        var items = data.items || [];

        this.state.items = items;
        this.state.page = data.page || 1;
        this.state.pages = data.pages || 1;

        this.grid.textContent = '';
        items.forEach(function (item) {
            self.grid.appendChild(self.tile(item));
        });

        if (this.empty) {
            this.empty.classList.toggle('d-none', items.length > 0);
        }

        if (this.counter) {
            this.counter.textContent = data.total ? this.state.page + ' / ' + this.state.pages : '';
        }

        if (this.prev) {
            this.prev.disabled = this.state.page <= 1;
        }

        if (this.next) {
            this.next.disabled = this.state.page >= this.state.pages;
        }

        this.updateFooter();
    };

    Picker.prototype.load = function (page) {
        var self = this;
        var url = this.fetchUrl
            + '?tab=' + encodeURIComponent(this.state.tab)
            + '&page=' + encodeURIComponent(page)
            + '&q=' + encodeURIComponent(this.state.query);

        this.setStatus('');

        fetch(url, {
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        }).then(function (response) {
            return response.json();
        }).then(function (data) {
            if (data.csrf) {
                self.csrf = data.csrf;
            }
            if (data.upload_url) {
                self.uploadUrl = data.upload_url;
            }
            self.render(data);
        }).catch(function () {
            self.grid.textContent = '';
            self.setStatus(self.modal.getAttribute('data-error-text') || 'Не удалось загрузить список.');
        });
    };

    Picker.prototype.uploadFile = function () {
        var self = this;
        var file = this.upload.files && this.upload.files[0];
        if (!file) {
            return;
        }

        var fd = new FormData();
        fd.append('file', file);
        this.setStatus('Загрузка…');

        fetch(this.uploadUrl, {
            method: 'POST',
            headers: { 'X-CSRF-Token': this.csrf },
            body: fd,
            credentials: 'same-origin'
        }).then(function (response) {
            return response.json();
        }).then(function (data) {
            self.upload.value = '';
            if (!data || !data.success) {
                self.setStatus((data && data.message) || 'Ошибка загрузки');
                return;
            }

            self.state.tab = 'recent';
            self.modal.querySelectorAll('[data-picker-tab]').forEach(function (item) {
                var isActive = item.getAttribute('data-picker-tab') === 'recent';
                item.classList.toggle('active', isActive);
                item.classList.toggle('bg-body-secondary', !isActive);
            });
            if (self.searchWrap) {
                self.searchWrap.classList.add('d-none');
            }
            self.setStatus('Загружено');
            self.load(1);

            var uploaded = {
                id: data.file.id,
                name: data.file.name,
                url: data.file.url,
                alt: '',
                thumb: data.file.url
            };

            if (self.mode === 'single') {
                self.finish([uploaded]);
            } else {
                var key = String(uploaded.id);
                if (!self.selected[key]) {
                    self.selected[key] = uploaded;
                    self.selectedOrder.push(uploaded.id);
                }
                self.updateFooter();
            }
        }).catch(function () {
            self.setStatus('Ошибка сети');
        });
    };

    Picker.prototype.open = function (options) {
        options = options || {};

        this.mode = options.mode === 'multiple' ? 'multiple' : 'single';
        this.onSelect = options.onSelect || null;
        this.allowNone = !!options.allowNone;
        this.selected = {};
        this.selectedOrder = [];

        if (this.none) {
            this.none.classList.toggle('d-none', !this.allowNone);
        }

        if (this.addButton) {
            this.addButton.setAttribute('data-label', options.addLabel || 'Вставить');
            this.addButton.setAttribute('data-label-many', options.addLabelMany || '{count} · Вставить');
        }

        this.updateFooter();

        if (options.reset) {
            this.state.tab = 'recent';
            this.state.query = '';
            this.state.page = 1;
            if (this.search) {
                this.search.value = '';
            }
            this.modal.querySelectorAll('[data-picker-tab]').forEach(function (item) {
                var isActive = item.getAttribute('data-picker-tab') === 'recent';
                item.classList.toggle('active', isActive);
                item.classList.toggle('bg-body-secondary', !isActive);
            });
            if (this.searchWrap) {
                this.searchWrap.classList.add('d-none');
            }
            this.loaded = true;
            this.load(1);
        }

        if (window.bootstrap) {
            bootstrap.Modal.getOrCreateInstance(this.modal).show();
        }
    };

    var instance = null;

    window.MediaPicker = {
        open: function (options) {
            var modal = document.getElementById('media-picker');
            if (!modal || !window.bootstrap) {
                return;
            }
            if (!instance) {
                instance = new Picker(modal);
            }
            instance.open(options);
        }
    };
})();
