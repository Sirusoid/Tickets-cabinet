(function () {
    'use strict';

    if (!window.bccPaymentConfig) {
        window.bccPaymentConfig = {
            csrfToken: '',
            ajaxUrl: '/ajax/payment.php',
            seatsAjaxUrl: '/ajax/cash.php',
            currencySymbol: '₸'
        };
    }

    const cfg = window.bccPaymentConfig;
    let currentSession = null;
    let selectedSeats = [];
    let renderer = null;
    let legend = null;

    const modal = document.getElementById('bccPaymentModal');
    const canvas = document.getElementById('bccSeatmapCanvas');
    const cartList = document.getElementById('bccCartList');
    const customerCartList = document.getElementById('bccCustomerCartList');
    const totalEl = document.getElementById('bccTotal');
    const promoInput = document.getElementById('bccPromoCode');
    const applyPromoBtn = document.getElementById('bccApplyPromoBtn');
    const promoStatus = document.getElementById('bccPromoStatus');
    const promoInfo = document.getElementById('bccPromoInfo');
    const promoInfoTitle = document.getElementById('bccPromoInfoTitle');
    const promoInfoText = document.getElementById('bccPromoInfoText');
    const summaryCount = document.getElementById('bccSummaryCount');
    const summarySubtotal = document.getElementById('bccSummarySubtotal');
    const summaryDiscountRow = document.getElementById('bccSummaryDiscountRow');
    const summaryDiscountLabel = document.getElementById('bccSummaryDiscountLabel');
    const summaryDiscount = document.getElementById('bccSummaryDiscount');
    const summaryTotal = document.getElementById('bccSummaryTotal');
    const orderSummary = document.getElementById('bccOrderSummary');
    const seatmapWrapper = document.getElementById('bccSeatmapWrapper');
    const generalAdmissionPanel = document.getElementById('bccGeneralAdmission');
    const generalAdmissionAvailability = document.getElementById('bccGeneralAdmissionAvailability');
    const generalAdmissionQuantity = document.getElementById('bccGeneralAdmissionQuantity');
    const generalAdmissionTotal = document.getElementById('bccGeneralAdmissionTotal');
    const payBtn = document.getElementById('bccPayBtn');
    const buyBtn = document.getElementById('bccBuyBtn');
    const reserveBtn = document.getElementById('bccReserveBtn');
    const reservationPanel = document.getElementById('bccClientReservationPanel');
    const reservationHint = document.getElementById('bccReservationHint');
    const purchaseLimitNote = document.getElementById('bccPurchaseLimitNote');
    const errorEl = document.getElementById('bccError');
    const stepSeats = document.getElementById('bccStepSeats');
    const stepCustomer = document.getElementById('bccStepCustomer');
    const totalBar = document.getElementById('bccTotalBar');
    const customerPhoneInput = document.getElementById('bccCustomerPhone');

    let currentZoom = 1;
    const MIN_ZOOM = 0.5;
    const MAX_ZOOM = 3;
    let clientHoldToken = '';
    let clientReservationEnabled = false;
    let clientReservationMinutes = 15;
    let maxTicketsPerUser = 6;
    let clientReserved = false;
    let appliedPromoCode = '';
    let appliedPromoDiscountCents = 0;
    let promoRequestSeq = 0;
    let promoPending = null;
    let promoDebounceTimer = null;
    let generalAdmission = false;
    let generalAdmissionAvailableSeats = [];
    let generalAdmissionMaxTickets = 6;

    // Consent checkboxes
    const consentData = document.getElementById('bccConsentData');
    const consentPayment = document.getElementById('bccConsentPayment');

    // Customer details inputs
    const nameInput = document.getElementById('bccCustomerName');
    const phoneInput = document.getElementById('bccCustomerPhone');
    const emailInput = document.getElementById('bccCustomerEmail');
    const emailError = document.getElementById('bccEmailError');
    let emailTouched = false;

    function phoneDigits(value) {
        return String(value || '').replace(/\D+/g, '');
    }

    function isCustomerEmailValid() {
        if (!emailInput) return false;
        const email = emailInput.value.trim();
        const parts = email.split('@');
        return email.length <= 254 && parts.length === 2 && parts[0].length <= 64
            && /^[a-z0-9!#$%&'*+\/=?^_`{|}~-]+(?:\.[a-z0-9!#$%&'*+\/=?^_`{|}~-]+)*@[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*\.[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/i.test(email);
    }

    function updateEmailFeedback() {
        if (!emailInput) return;
        const invalid = emailTouched && !isCustomerEmailValid();
        emailInput.setAttribute('aria-invalid', invalid ? 'true' : 'false');
        if (emailError) emailError.hidden = !invalid;
    }

    function updatePayBtnState() {
        const consent = consentData && consentPayment && consentData.checked && consentPayment.checked;
        const count = selectedSeats.length;
        const overLimit = count > maxTicketsPerUser;
        const nameFilled = nameInput && nameInput.value.trim().length > 0;
        const phoneFilled = phoneInput && phoneDigits(phoneInput.value).length > 0;
        if (payBtn) payBtn.disabled = !consent || !nameFilled || !phoneFilled || !isCustomerEmailValid() || count === 0 || overLimit;
    }

    function isPaymentFormValid() {
        const consent = consentData && consentPayment && consentData.checked && consentPayment.checked;
        const nameFilled = nameInput && nameInput.value.trim().length > 0;
        const phoneFilled = phoneInput && phoneDigits(phoneInput.value).length > 0;
        const count = selectedSeats.length;
        const overLimit = count > maxTicketsPerUser;
        return consent && nameFilled && phoneFilled && isCustomerEmailValid() && count > 0 && !overLimit;
    }

    if (consentData) consentData.addEventListener('change', updatePayBtnState);
    if (consentPayment) consentPayment.addEventListener('change', updatePayBtnState);
    if (nameInput) nameInput.addEventListener('input', updatePayBtnState);
    if (phoneInput) phoneInput.addEventListener('input', updatePayBtnState);
    if (emailInput) {
        emailInput.addEventListener('input', function () {
            updateEmailFeedback();
            updatePayBtnState();
        });
        emailInput.addEventListener('blur', function () {
            emailTouched = true;
            updateEmailFeedback();
        });
    }
    if (applyPromoBtn) applyPromoBtn.addEventListener('click', function () { applyPromoCode(); });
    if (generalAdmissionQuantity) {
        generalAdmissionQuantity.addEventListener('input', updateGeneralAdmissionSelection);
        generalAdmissionQuantity.addEventListener('change', updateGeneralAdmissionSelection);
    }
    if (promoInput) {
        promoInput.addEventListener('input', function () {
            const normalized = getEnteredPromoCode();
            if (promoInput.value !== normalized) promoInput.value = normalized;
            window.clearTimeout(promoDebounceTimer);
            if (normalized !== appliedPromoCode) resetAppliedPromo('');
            if (normalized.length >= 4 && normalized !== appliedPromoCode) {
                promoDebounceTimer = window.setTimeout(function () { applyPromoCode({ auto: true }); }, 600);
            }
        });
        promoInput.addEventListener('keydown', function (event) {
            if (event.key === 'Enter') {
                event.preventDefault();
                applyPromoCode();
            }
        });
    }

    function formatCustomerPhone(value) {
        let digits = phoneDigits(value);
        if (digits.charAt(0) === '8') digits = '7' + digits.slice(1);
        if (digits.length === 10 && digits.charAt(0) !== '7') digits = '7' + digits;
        if (digits.charAt(0) !== '7') return digits ? '+' + digits : '';
        digits = digits.slice(0, 11);
        const rest = digits.slice(1);
        let formatted = '+7';
        if (rest.length > 0) formatted += ' ' + rest.slice(0, 3);
        if (rest.length > 3) formatted += ' ' + rest.slice(3, 6);
        if (rest.length > 6) formatted += ' ' + rest.slice(6, 8);
        if (rest.length > 8) formatted += ' ' + rest.slice(8, 10);
        return formatted;
    }

    function canonicalCustomerPhone(value) {
        const digits = phoneDigits(formatCustomerPhone(value));
        return digits ? '+' + digits : '';
    }

    if (customerPhoneInput) {
        customerPhoneInput.addEventListener('input', function () {
            const formatted = formatCustomerPhone(this.value);
            if (this.value !== formatted) {
                this.value = formatted;
                try { this.setSelectionRange(formatted.length, formatted.length); } catch (e) {}
            }
        });
    }

    function createClientHoldToken() {
        if (window.crypto && typeof window.crypto.randomUUID === 'function') return window.crypto.randomUUID();
        return 'widget-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2);
    }

    function showError(msg) {
        errorEl.textContent = msg;
        errorEl.style.display = 'block';
    }

    function hideError() {
        errorEl.textContent = '';
        errorEl.style.display = 'none';
    }

    function getEnteredPromoCode() {
        return promoInput ? promoInput.value.toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 12) : '';
    }

    function setPromoStatus(text, kind) {
        if (!promoStatus) return;
        promoStatus.textContent = text || '';
        promoStatus.className = 'bcc-promo-status' + (kind ? ' is-' + kind : '');
    }

    function setPromoBusy(busy) {
        if (!applyPromoBtn) return;
        applyPromoBtn.disabled = busy;
        applyPromoBtn.textContent = busy ? 'Проверка…' : 'Применить';
    }

    function showPromoInfo(payload) {
        if (!promoInfo) return;
        if (promoInfoTitle) {
            promoInfoTitle.textContent = 'Промокод ' + payload.code + (payload.discount_label ? ': скидка ' + payload.discount_label : '');
        }
        if (promoInfoText) promoInfoText.textContent = payload.description || '';
        promoInfo.style.display = '';
    }

    function clearAppliedPromo() {
        appliedPromoCode = '';
        appliedPromoDiscountCents = 0;
        if (promoInfo) promoInfo.style.display = 'none';
    }

    function resetAppliedPromo(message, kind) {
        const hadPromo = !!appliedPromoCode;
        promoRequestSeq++;
        promoPending = null;
        window.clearTimeout(promoDebounceTimer);
        clearAppliedPromo();
        setPromoBusy(false);
        setPromoStatus(message, kind);
        if (hadPromo) updateTotal();
    }

    function applyPromoCode(options) {
        const auto = !!(options && options.auto);
        const code = getEnteredPromoCode();
        window.clearTimeout(promoDebounceTimer);
        if (!promoInput) return Promise.resolve(false);
        if (!code) {
            if (!auto) setPromoStatus('Введите промокод.', 'error');
            return Promise.resolve(false);
        }
        if (!currentSession || selectedSeats.length === 0) {
            if (!auto) setPromoStatus('Сначала выберите места.', 'error');
            return Promise.resolve(false);
        }
        if (code === appliedPromoCode) return Promise.resolve(true);

        const requestSeq = ++promoRequestSeq;
        setPromoBusy(true);
        setPromoStatus('Проверяем промокод…', '');
        const request = fetch(cfg.ajaxUrl + '?action=validate_promo', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                session_id: currentSession.id || currentSession.session_id,
                promo_code: code,
                seats: selectedSeats.map(function (seat) { return { identifier: seat.identifier }; })
            })
        }).then(function (response) {
            return response.json().catch(function () { return null; }).then(function (payload) {
                if (!payload || !payload.success) {
                    const failure = new Error((payload && payload.message) || 'Не удалось применить промокод.');
                    failure.isPromoError = true;
                    throw failure;
                }
                return payload;
            });
        }).then(function (payload) {
            if (requestSeq !== promoRequestSeq) return false;
            appliedPromoCode = payload.code;
            appliedPromoDiscountCents = Number(payload.discount_cents) || 0;
            promoInput.value = appliedPromoCode;
            setPromoStatus('Промокод применён.', 'success');
            showPromoInfo(payload);
            updateTotal();
            return true;
        }).catch(function (error) {
            if (requestSeq !== promoRequestSeq) return false;
            clearAppliedPromo();
            setPromoStatus(
                error && error.isPromoError ? error.message : 'Не удалось проверить промокод. Оплатить заказ можно и без него.',
                'error'
            );
            updateTotal();
            return false;
        }).then(function (result) {
            if (requestSeq === promoRequestSeq) {
                setPromoBusy(false);
                promoPending = null;
            }
            return result;
        });
        promoPending = request;
        return request;
    }

    function formatMoney(amount) {
        return Number(amount).toLocaleString('ru-KZ', { minimumFractionDigits: 0, maximumFractionDigits: 2 });
    }

    function updateGeneralAdmissionSelection() {
        if (!generalAdmission || !generalAdmissionQuantity) return;
        var quantity = Math.max(0, Math.min(generalAdmissionAvailableSeats.length, generalAdmissionMaxTickets, parseInt(generalAdmissionQuantity.value, 10) || 0));
        generalAdmissionQuantity.value = quantity || '';
        selectedSeats = generalAdmissionAvailableSeats.slice(0, quantity).map(function (number) {
            return {
                identifier: 'GA-' + String(number).padStart(5, '0'),
                original_price: Number(currentSession.base_price) || 0,
                row: 'Свободный вход',
                col: number
            };
        });
        if (generalAdmissionTotal) {
            generalAdmissionTotal.textContent = 'Выбрано ' + quantity + ' из ' + generalAdmissionAvailableSeats.length
                + ' доступных мест · ' + formatMoney(quantity * (Number(currentSession.base_price) || 0)) + ' ' + cfg.currencySymbol;
        }
        if (renderer && renderer.selectSeats) renderer.selectSeats([]);
        updateCart();
    }

    function configureGeneralAdmission(payload, session) {
        generalAdmission = payload.general_admission === true;
        generalAdmissionMaxTickets = Number(payload.max_tickets_per_user || 6);
        if (seatmapWrapper) seatmapWrapper.style.display = generalAdmission ? 'none' : '';
        if (generalAdmissionPanel) generalAdmissionPanel.style.display = generalAdmission ? 'block' : 'none';
        if (!generalAdmission) return;

        var sold = {};
        (payload.sold_seats || []).forEach(function (seat) {
            sold[String(seat).replace(/:/g, '-')] = true;
        });
        var held = {};
        (payload.held_seats || []).forEach(function (seat) {
            var key = typeof seat === 'object' ? (seat.seat_key || seat.key) : seat;
            if (key) held[String(key).replace(/:/g, '-')] = true;
        });
        generalAdmissionAvailableSeats = [];
        for (var number = 1; number <= Number(session.capacity || 0); number++) {
            var key = 'GA-' + String(number).padStart(5, '0');
            if (!sold[key] && !held[key]) generalAdmissionAvailableSeats.push(number);
        }

        if (generalAdmissionAvailability) {
            generalAdmissionAvailability.textContent = generalAdmissionAvailableSeats.length
                ? 'Доступно мест: ' + generalAdmissionAvailableSeats.length + ' · цена билета ' + formatMoney(session.base_price) + ' ' + cfg.currencySymbol
                : 'Свободных мест больше нет.';
        }
        if (generalAdmissionQuantity) {
            generalAdmissionQuantity.max = String(Math.min(generalAdmissionAvailableSeats.length, generalAdmissionMaxTickets));
            generalAdmissionQuantity.value = generalAdmissionAvailableSeats.length ? '1' : '';
            generalAdmissionQuantity.disabled = generalAdmissionAvailableSeats.length === 0;
        }
        if (buyBtn) buyBtn.disabled = generalAdmissionAvailableSeats.length === 0;
        if (generalAdmissionTotal) generalAdmissionTotal.textContent = '';
        updateGeneralAdmissionSelection();
    }

    function formatSessionDate(datetime) {
        if (!datetime) return '';
        var d;
        try {
            d = new Date(datetime);
            if (isNaN(d.getTime())) d = new Date(datetime.replace(' ', 'T'));
        } catch (e) {
            return '';
        }
        if (isNaN(d.getTime())) return '';
        var weekdays = ['вс', 'пн', 'вт', 'ср', 'чт', 'пт', 'сб'];
        var months = ['января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];
        var wd = weekdays[d.getDay()];
        var day = d.getDate();
        var month = months[d.getMonth()];
        var year = d.getFullYear();
        var hours = String(d.getHours()).padStart(2, '0');
        var minutes = String(d.getMinutes()).padStart(2, '0');
        return wd + ', ' + day + ' ' + month + ' ' + year + ', ' + hours + ':' + minutes;
    }

    function updateHeaderDate(session) {
        var subtitle = document.querySelector('.bcc-modal-subtitle[data-session-datetime]');
        if (subtitle) {
            var dt = subtitle.getAttribute('data-session-datetime');
            if (dt) subtitle.textContent = formatSessionDate(dt);
        } else if (session && session.start_time) {
            var title = document.querySelector('.bcc-modal-title');
            if (title) {
                var existing = title.querySelector('.bcc-modal-subtitle');
                if (!existing) {
                    existing = document.createElement('span');
                    existing.className = 'bcc-modal-subtitle';
                    title.appendChild(existing);
                }
                existing.textContent = formatSessionDate(session.start_time);
            }
        }
    }

    function openModal(sessionId) {
        currentSession = null;
        selectedSeats = [];
        generalAdmission = false;
        generalAdmissionAvailableSeats = [];
        if (seatmapWrapper) seatmapWrapper.style.display = '';
        if (generalAdmissionPanel) generalAdmissionPanel.style.display = 'none';
        resetAppliedPromo('');
        generalAdmission = false;
        generalAdmissionAvailableSeats = [];
        if (promoInput) promoInput.value = String(window.bccInitialPromoCode || '').toUpperCase();
        currentZoom = 1;
        clientHoldToken = createClientHoldToken();
        clientReserved = false;
        hideError();
        if (payBtn) payBtn.disabled = true;
        if (payBtn) payBtn.textContent = 'Перейти к оплате';
        if (cartList) cartList.innerHTML = '';
        if (customerCartList) customerCartList.innerHTML = '';
        if (reserveBtn) reserveBtn.textContent = 'Зарезервировать места';
        updateTotal();
        showStep('seats');
        modal.style.display = 'block';
        loadSession(sessionId);
    }

    function closeModal() {
        modal.style.display = 'none';
        currentSession = null;
        selectedSeats = [];
        currentZoom = 1;
        hideError();
        if (typeof cfg.onClose === 'function') {
            cfg.onClose();
        }
    }

    function showStep(step) {
        if (step === 'customer') {
            if (stepSeats) {
                stepSeats.classList.remove('active');
                stepSeats.style.display = 'none';
            }
            if (stepCustomer) {
                stepCustomer.classList.add('active');
                stepCustomer.style.display = 'flex';
            }
            if (totalBar) totalBar.style.display = 'none';
            if (stepCustomer) stepCustomer.scrollTop = 0;
            renderCustomerCart();
            renderOrderSummary();
            if (promoInput && getEnteredPromoCode() && !appliedPromoCode) {
                applyPromoCode({ auto: true });
            }
        } else {
            if (stepSeats) {
                stepSeats.classList.add('active');
                stepSeats.style.display = 'flex';
            }
            if (stepCustomer) {
                stepCustomer.classList.remove('active');
                stepCustomer.style.display = 'none';
            }
            if (totalBar) totalBar.style.display = 'flex';
        }
    }

    function renderOrderSummary() {
        if (!summaryTotal) return;
        const subtotal = selectedSeats.reduce(function (sum, s) { return sum + s.original_price; }, 0);
        const giftTotal = selectedSeats.reduce(function (sum, s) {
            return sum + (s.gift_selected && currentSession && currentSession.promotion_enabled
                ? Number(currentSession.promotion_gift_price) || 0
                : 0);
        }, 0);
        const discount = appliedPromoCode ? Math.min(subtotal, appliedPromoDiscountCents / 100) : 0;
        summaryCount.textContent = String(selectedSeats.length);
        summarySubtotal.textContent = formatMoney(subtotal + giftTotal) + ' ' + cfg.currencySymbol;
        if (orderSummary) orderSummary.style.display = discount > 0 || giftTotal > 0 ? '' : 'none';
        if (summaryDiscountRow) summaryDiscountRow.style.display = discount > 0 ? '' : 'none';
        if (discount > 0) {
            summaryDiscountLabel.textContent = 'Скидка по промокоду ' + appliedPromoCode;
            summaryDiscount.textContent = '−' + formatMoney(discount) + ' ' + cfg.currencySymbol;
        }
        summaryTotal.textContent = formatMoney(Math.max(0, subtotal - discount)) + ' ' + cfg.currencySymbol;
    }

    function updateTotal() {
        const subtotal = selectedSeats.reduce(function (sum, s) { return sum + s.original_price; }, 0);
        const giftTotal = selectedSeats.reduce(function (sum, s) {
            return sum + (s.gift_selected && currentSession && currentSession.promotion_enabled
                ? Number(currentSession.promotion_gift_price) || 0
                : 0);
        }, 0);
        const total = Math.max(0, subtotal + giftTotal - (appliedPromoCode ? appliedPromoDiscountCents / 100 : 0));
        const count = selectedSeats.length;
        const overLimit = count > maxTicketsPerUser;
        if (totalEl) totalEl.textContent = formatMoney(total) + ' ' + cfg.currencySymbol;
        renderOrderSummary();
        if (buyBtn) buyBtn.disabled = count === 0 || overLimit;
        if (payBtn) updatePayBtnState();
        if (reserveBtn) {
            reserveBtn.disabled = count === 0 || overLimit || clientReserved || !clientReservationEnabled;
            if (clientReserved) reserveBtn.textContent = 'Места зарезервированы';
        }
        if (purchaseLimitNote) {
            purchaseLimitNote.textContent = overLimit
                ? 'В одном заказе можно выбрать не более ' + maxTicketsPerUser + ' билетов.'
                : 'Лимит одного заказа: ' + maxTicketsPerUser + ' билетов.';
            purchaseLimitNote.style.display = 'block';
        }
        if (totalBar) {
            const onCustomerStep = stepCustomer && stepCustomer.classList.contains('active');
            totalBar.style.display = onCustomerStep ? 'none' : 'flex';
        }
    }

    function updateReservationUi() {
        if (reservationPanel) reservationPanel.style.display = clientReservationEnabled ? 'block' : 'none';
        if (purchaseLimitNote) {
            purchaseLimitNote.textContent = 'Можно купить не более ' + maxTicketsPerUser + ' билетов на один сеанс.';
            purchaseLimitNote.style.display = 'block';
        }
        if (reservationHint) {
            reservationHint.textContent = clientReservationEnabled
                ? 'Резерв действует ' + clientReservationMinutes + ' минут.'
                : '';
        }
        updateTotal();
    }

    function reserveSelectedSeats() {
        if (!clientReservationEnabled || clientReserved || selectedSeats.length === 0) return;
        hideError();
        reserveBtn.disabled = true;
        reserveBtn.textContent = 'Резервирование...';
        fetch(cfg.seatsAjaxUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                action: 'client_hold',
                session_id: currentSession.id || currentSession.session_id,
                token: clientHoldToken,
                seats: selectedSeats.map(function (seat) { return { identifier: seat.identifier }; })
            })
        })
            .then(function (response) { return response.json(); })
            .then(function (data) {
                if (!data.success) throw new Error(data.message || 'Не удалось зарезервировать места');
                clientReserved = true;
                if (reservationHint) reservationHint.textContent = 'Места зарезервированы до ' + formatSessionDate(data.expires_at) + '.';
                updateTotal();
            })
            .catch(function (error) {
                reserveBtn.disabled = false;
                reserveBtn.textContent = 'Зарезервировать места';
                showError(error.message);
            });
    }

    function setZoom(delta) {
        if (!renderer || !renderer.zoomTo) return;
        currentZoom = Math.max(MIN_ZOOM, Math.min(MAX_ZOOM, currentZoom + delta));
        const internal = renderer.getInternal();
        const baseScale = (internal && internal._fit && internal._fit._baseScale) || (internal && internal._fit && internal._fit.scale) || 1;
        const newScale = baseScale * currentZoom;
        renderer.zoomTo(newScale);
    }

    function loadSession(sessionId) {
        fetch(cfg.seatsAjaxUrl + '?action=session&session_id=' + encodeURIComponent(sessionId))
            .then(r => r.json())
            .then(data => {
                if (!data.success) {
                    var msg = data.message || 'Не удалось загрузить сеанс';
                    var subtitleEl = document.querySelector('.bcc-modal-subtitle[data-session-datetime]');
                    if (subtitleEl) {
                        var dtAttr = subtitleEl.getAttribute('data-session-datetime');
                        if (dtAttr) subtitleEl.textContent = formatSessionDate(dtAttr);
                    }
                    if (canvas) canvas.style.display = 'none';
                    var zoomControls = seatmapWrapper ? seatmapWrapper.querySelector('.seatmap-zoom-controls') : null;
                    if (zoomControls) zoomControls.style.display = 'none';
                    if (legend) legend.style.display = 'none';
                    if (generalAdmissionPanel) generalAdmissionPanel.style.display = 'none';
                    var msgEl = document.getElementById('bccNoTicketsMsg');
                    if (!msgEl && seatmapWrapper) {
                        msgEl = document.createElement('div');
                        msgEl.id = 'bccNoTicketsMsg';
                        msgEl.style.cssText = 'display:flex;align-items:center;justify-content:center;min-height:200px;font-size:1.1rem;color:#000;';
                        seatmapWrapper.appendChild(msgEl);
                    }
                    if (msgEl) { msgEl.textContent = msg; msgEl.style.display = 'flex'; }
                    showError(msg);
                    return;
                }
                const payload = data.data || data;
                currentSession = payload.session || payload;
                currentSession.id = currentSession.id || currentSession.session_id || sessionId;
                currentSession.sold_seats = payload.sold_seats || currentSession.sold_seats || [];
                currentSession.held_seats = payload.held_seats || currentSession.held_seats || [];
                currentSession.price_ranges = payload.price_ranges || currentSession.price_ranges || [];
                currentSession.start_time = currentSession.start_time || payload.start_time || '';
                clientReservationEnabled = payload.client_reservation_enabled === true;
                clientReservationMinutes = Number(payload.client_reservation_minutes || 15);
                maxTicketsPerUser = Number(payload.max_tickets_per_user || 6);
                if (payload.hall_seatmap && !currentSession.hall_seatmap) {
                    currentSession.hall_seatmap = payload.hall_seatmap;
                }
                configureGeneralAdmission(payload, currentSession);
                var noTicketsMsg = document.getElementById('bccNoTicketsMsg');
                if (noTicketsMsg) noTicketsMsg.style.display = 'none';
                if (canvas) canvas.style.display = '';
                var zoomControls2 = seatmapWrapper ? seatmapWrapper.querySelector('.seatmap-zoom-controls') : null;
                if (zoomControls2) zoomControls2.style.display = '';
                updateHeaderDate(currentSession);
                updateReservationUi();
                if (!generalAdmission) initSeatmap(currentSession);
            })
            .catch(() => {
                showError('Ошибка загрузки сеанса');
            });
    }

    function initSeatmap(session) {
        if (!canvas || !window.SeatingCanvasRender) return;

        // Парсим вспомогательные поля
        function tryParse(v) {
            if (!v) return null;
            if (typeof v !== 'string') return v;
            try { return JSON.parse(v); } catch (e) { return null; }
        }

        // Приоритет: session.seat_map (содержит геометрию + цены из редактора),
        // fallback: hall_seatmap / hall.seatmap / seatmap
        let seatmap = tryParse(session.seat_map);
        let fallbackSeatmap = null;
        if (session.hall && session.hall.seatmap) fallbackSeatmap = session.hall.seatmap;
        else if (session.seatmap) fallbackSeatmap = session.seatmap;
        else if (session.hall_seatmap) fallbackSeatmap = session.hall_seatmap;
        fallbackSeatmap = tryParse(fallbackSeatmap);

        // Если session.seat_map не содержит геометрии (rows), используем fallback
        if (!seatmap || !Array.isArray(seatmap.rows) || seatmap.rows.length === 0) {
            seatmap = fallbackSeatmap;
        }

        // Если session.seat_map содержит только цены (seats), мержим их в схему
        if (fallbackSeatmap && fallbackSeatmap !== seatmap) {
            const priceMap = tryParse(session.seat_map);
            if (priceMap && priceMap.seats && Object.keys(priceMap.seats).length) {
                seatmap.seats = Object.assign({}, seatmap.seats || {}, priceMap.seats);
            }
        }

        if (!seatmap) {
            showError('Схема зала не загружена');
            return;
        }

        // Reuse existing canvas element; do NOT remove it from DOM or create new one.
        if (renderer && typeof renderer.setLayout === 'function') {
            renderer.setLayout(seatmap);
        } else {
            renderer = window.SeatingCanvasRender.init('bccSeatmapCanvas', {
                seatmap: seatmap,
                interactive: true,
                hideLabelsWhenNoPrice: true,
                plainUnavailableSeats: true,
                soldColor: '#bdbdbd',
                reservedColor: '#ffd966'
            });
        }
        if (!renderer) {
            showError('Не удалось инициализировать схему зала');
            return;
        }
        if (typeof renderer.setPlainUnavailableSeats === 'function') {
            renderer.setPlainUnavailableSeats(true);
        } else if (renderer._internal) {
            renderer._internal.plainUnavailableSeats = true;
        }

        // Применяем ценовые зоны
        const priceRanges = session.price_ranges || (session.hall && session.hall.price_ranges) || [];
        let pricedSeats = {};
        let pricedColors = {};
        if (seatmap && seatmap.seats && typeof seatmap.seats === 'object') {
            Object.keys(seatmap.seats).forEach(function (k) {
                const s = seatmap.seats[k];
                if (s && s.meta && s.meta.price !== undefined && s.meta.price !== null && String(s.meta.price).trim() !== '') {
                    const p = Number(s.meta.price);
                    if (p > 0) {
                        pricedSeats[k] = p;
                        if (s.meta.color) pricedColors[p] = s.meta.color;
                    }
                }
            });
        }
        if (Array.isArray(priceRanges)) {
            priceRanges.forEach(function (g) {
                if (!g) return;
                const price = Number(g.price !== undefined && g.price !== null && g.price !== '' ? g.price : (g.value ?? g.p ?? null));
                if (!isFinite(price) || price <= 0) return;
                if (g.color) pricedColors[price] = g.color;
                if (Array.isArray(g.seat_ids)) {
                    g.seat_ids.forEach(function (sid) {
                        pricedSeats[sid] = price;
                        pricedSeats[sid.replace(/:/g, '-')] = price;
                    });
                } else if (g.row_start !== undefined || g.row_end !== undefined) {
                    const rowStart = Number(g.row_start);
                    const rowEnd = Number(g.row_end);
                    if (isFinite(rowStart) && isFinite(rowEnd)) {
                        Object.keys(seatmap.seats || {}).forEach(function (k) {
                            const parts = k.split(/[-:]/);
                            const r = Number(parts[0]);
                            if (r >= Math.min(rowStart, rowEnd) && r <= Math.max(rowStart, rowEnd)) {
                                pricedSeats[k] = price;
                            }
                        });
                    }
                }
            });
        }
        renderer.applyPriceMap(pricedSeats, pricedColors);

        // Помечаем проданные/зарезервированные
        const soldKeys = [];
        const heldKeys = [];
        if (Array.isArray(session.sold_seats)) {
            session.sold_seats.forEach(function (k) {
                soldKeys.push(k);
                if (k.indexOf(':') !== -1) soldKeys.push(k.replace(/:/g, '-'));
            });
        }
        if (Array.isArray(session.held_seats)) {
            session.held_seats.forEach(function (h) {
                var hk = typeof h === 'object' ? (h.seat_key || h.key) : h;
                if (hk) {
                    heldKeys.push(hk);
                    if (String(hk).indexOf(':') !== -1) heldKeys.push(String(hk).replace(/:/g, '-'));
                }
            });
        }
        renderer.setSoldSeats(soldKeys);
        renderer.setReservedSeats(heldKeys);

        // Avoid duplicating click listeners on repeated opens
        if (!renderer._bccClickBound) {
            renderer.on('seat:click', function (key, hit) {
                if (!hit || !hit.seat) return;
                toggleSeat(hit.seat, hit.seat.row, hit.seat.col);
            });
            renderer._bccClickBound = true;
        }

        // Приводим схему к размеру контейнера
        renderer.fitToCanvas();
        // Запоминаем базовый scale, чтобы zoom считался от него
        if (renderer.getInternal && renderer.getInternal()._fit) {
            renderer.getInternal()._fit._baseScale = renderer.getInternal()._fit.scale || 1;
        }
        currentZoom = 1;
        renderer.render();

        // Легенда — clear previous inline legend content and render fresh
        const legendContainer = document.getElementById('bccLegend');
        if (window.LegendCanvas && legendContainer) {
            legendContainer.innerHTML = '';
            legend = window.LegendCanvas.init('bccSeatmapCanvas', {
                boxSize: 12,
                gap: 6,
                itemGap: 10,
                fontSize: 13,
                container: legendContainer
            });
            if (legend && typeof legend.attachToRenderer === 'function') {
                legend.attachToRenderer(renderer);
            }
            if (legend && typeof legend.setPricedColors === 'function') {
                legend.setPricedColors(pricedColors);
            }
            if (legend && typeof legend.renderLegend === 'function') {
                legend.renderLegend();
            }
        }
    }

    function getSeatKey(seat, row, col) {
        if (seat && seat.identifier) return seat.identifier;
        return row + '-' + col;
    }

    function getSeatPrice(seat, row, col) {
        if (seat && typeof seat.price === 'number') return seat.price;
        if (seat && typeof seat.price === 'string') return parseFloat(seat.price) || 0;
        const key = row + '-' + col;
        const colonKey = row + ':' + col;
        if (renderer && renderer._internal && renderer._internal.pricedSeats) {
            const map = renderer._internal.pricedSeats;
            if (map[key] !== undefined) return Number(map[key]) || 0;
            if (map[colonKey] !== undefined) return Number(map[colonKey]) || 0;
            if (seat && seat.key && map[seat.key] !== undefined) return Number(map[seat.key]) || 0;
        }
        return 0;
    }

    function isSold(key) {
        if (!renderer || !renderer._internal) return false;
        return !!(renderer._internal.soldSeats[key.replace(':', '-')]
               || renderer._internal.soldSeats[key.replace(/-/g, ':')]);
    }

    function isReserved(key) {
        if (!renderer || !renderer._internal) return false;
        return !!(renderer._internal.reservedSeats[key.replace(':', '-')]
               || renderer._internal.reservedSeats[key.replace(/-/g, ':')]);
    }

    function toggleSeat(seat, row, col) {
        const key = getSeatKey(seat, row, col);
        const normKey = key.replace(':', '-');
        const price = getSeatPrice(seat, row, col);
        if (price <= 0 || isSold(normKey) || isReserved(normKey)) return;
        const idx = selectedSeats.findIndex(s => s.identifier === key);

        if (idx !== -1) {
            selectedSeats.splice(idx, 1);
        } else {
            selectedSeats.push({ identifier: key, original_price: price, row: row, col: col });
        }
        renderer.selectSeats(selectedSeats.map(function (s) { return s.identifier; }));
        updateCart();
    }

    function updateCart() {
        resetAppliedPromo('');
        if (!cartList) return;
        cartList.innerHTML = '';
        if (selectedSeats.length === 0) {
            const empty = document.createElement('div');
            empty.className = 'bcc-cart-empty';
            empty.textContent = generalAdmission ? 'Укажите количество мест' : 'Выберите места на схеме зала';
            cartList.appendChild(empty);
        } else {
            selectedSeats.forEach(function (s, idx) {
                cartList.appendChild(createSeatCard(s, idx));
            });
        }
        if (stepCustomer && stepCustomer.style.display !== 'none') renderCustomerCart();
        updateTotal();
        if (promoInput && getEnteredPromoCode() && stepCustomer && stepCustomer.classList.contains('active')) {
            applyPromoCode({ auto: true });
        }
    }

    function createSeatCard(s, idx) {
        const card = document.createElement('div');
        card.className = 'bcc-seat-card';
        const info = document.createElement('div');
        info.className = 'bcc-seat-card-info';
        const title = document.createElement('span');
        title.className = 'bcc-seat-card-title';
        title.textContent = generalAdmission ? 'Свободная рассадка' : s.row + ' ряд, ' + s.col + ' место';
        const meta = document.createElement('span');
        meta.className = 'bcc-seat-card-meta';
        meta.textContent = 'Взрослый';
        info.appendChild(title);
        info.appendChild(meta);
        const right = document.createElement('div');
        right.style.display = 'flex';
        right.style.alignItems = 'center';
        const price = document.createElement('span');
        price.className = 'bcc-seat-card-price';
        const giftPrice = s.gift_selected && currentSession && currentSession.promotion_enabled
            ? Number(currentSession.promotion_gift_price) || 0
            : 0;
        price.textContent = formatMoney(Number(s.original_price) + giftPrice) + ' ' + cfg.currencySymbol;
        if (currentSession && currentSession.promotion_enabled) {
            const giftSelect = document.createElement('select');
            giftSelect.className = 'form-control';
            giftSelect.style.marginTop = '6px';
            giftSelect.innerHTML = '<option value="0">Без подарка</option>';
            const giftOption = document.createElement('option');
            giftOption.value = '1';
            giftOption.textContent = 'С подарком: ' + String(currentSession.promotion_gift_name || 'Подарок')
                + ' +' + formatMoney(Number(currentSession.promotion_gift_price) || 0) + ' ' + cfg.currencySymbol;
            giftSelect.appendChild(giftOption);
            giftSelect.value = s.gift_selected ? '1' : '0';
            giftSelect.addEventListener('change', function () {
                s.gift_selected = giftSelect.value === '1';
                updateCart();
            });
            info.appendChild(giftSelect);
        }
        const remove = document.createElement('button');
        remove.className = 'bcc-seat-card-remove';
        remove.setAttribute('aria-label', 'Убрать билет');
        remove.innerHTML = '&times;';
        remove.addEventListener('click', function () {
            if (generalAdmission) {
                if (generalAdmissionQuantity) generalAdmissionQuantity.value = String(Math.max(0, selectedSeats.length - 1));
                updateGeneralAdmissionSelection();
                return;
            }
            selectedSeats.splice(idx, 1);
            if (renderer) renderer.selectSeats(selectedSeats.map(function (seat) { return seat.identifier; }));
            updateCart();
        });
        right.appendChild(price);
        right.appendChild(remove);
        card.appendChild(info);
        card.appendChild(right);
        return card;
    }

    function renderCustomerCart() {
        if (!customerCartList) return;
        customerCartList.innerHTML = '';
        if (selectedSeats.length === 0) {
            const empty = document.createElement('div');
            empty.className = 'bcc-cart-empty';
            empty.textContent = 'Места не выбраны';
            customerCartList.appendChild(empty);
            return;
        }
        selectedSeats.forEach(function (s) {
            const card = document.createElement('div');
            card.className = 'bcc-seat-card';
            const info = document.createElement('div');
            info.className = 'bcc-seat-card-info';
            const title = document.createElement('span');
            title.className = 'bcc-seat-card-title';
            title.textContent = generalAdmission ? 'Свободная рассадка' : s.row + ' ряд, ' + s.col + ' место';
            const meta = document.createElement('span');
            meta.className = 'bcc-seat-card-meta';
            meta.textContent = 'Взрослый';
            info.appendChild(title);
            info.appendChild(meta);
            const price = document.createElement('span');
            price.className = 'bcc-seat-card-price';
            const giftPrice = s.gift_selected && currentSession && currentSession.promotion_enabled
                ? Number(currentSession.promotion_gift_price) || 0
                : 0;
            price.textContent = formatMoney(Number(s.original_price) + giftPrice) + ' ' + cfg.currencySymbol;
            if (currentSession && currentSession.promotion_enabled) {
                const giftSelect = document.createElement('select');
                giftSelect.className = 'form-control';
                giftSelect.style.marginTop = '6px';
                giftSelect.innerHTML = '<option value="0">Без подарка</option>';
                const giftOption = document.createElement('option');
                giftOption.value = '1';
                giftOption.textContent = 'С подарком: ' + String(currentSession.promotion_gift_name || 'Подарок')
                    + ' +' + formatMoney(Number(currentSession.promotion_gift_price) || 0) + ' ' + cfg.currencySymbol;
                giftSelect.appendChild(giftOption);
                giftSelect.value = s.gift_selected ? '1' : '0';
                giftSelect.addEventListener('change', function () {
                    s.gift_selected = giftSelect.value === '1';
                    renderCustomerCart();
                    updateTotal();
                });
                info.appendChild(giftSelect);
            }
            card.appendChild(info);
            card.appendChild(price);
            customerCartList.appendChild(card);
        });
    }

    function validatePhone(phone) {
        const digits = phoneDigits(phone);
        return digits.length >= 10;
    }

    function startPayment() {
        if (!isCustomerEmailValid()) {
            emailTouched = true;
            updateEmailFeedback();
            showError('Укажите корректный email, например name@example.com');
            return;
        }
        // Guard: block payment if form is not fully valid.
        // The button should already be disabled via updatePayBtnState(),
        // but we check here to prevent any edge cases where clicks slip through.
        if (!isPaymentFormValid()) {
            showError('Заполните все обязательные поля: Имя, Телефон, Email и отметьте оба чекбокса.');
            return;
        }

        hideError();
        if (!currentSession) {
            showError('Сеанс не загружен');
            return;
        }
        if (selectedSeats.length === 0) {
            showError('Выберите места');
            return;
        }
        if (selectedSeats.length > maxTicketsPerUser) {
            showError('В одном заказе можно оформить не более ' + maxTicketsPerUser + ' билетов.');
            return;
        }
        const phone = canonicalCustomerPhone(document.getElementById('bccCustomerPhone').value);
        const name = document.getElementById('bccCustomerName').value.trim();
        const email = document.getElementById('bccCustomerEmail').value.trim();

        if (!name) {
            showError('Введите имя');
            return;
        }
        if (!email) {
            showError('Введите email');
            return;
        }
        if (!validatePhone(phone)) {
            showError('Введите корректный номер телефона');
            return;
        }

        payBtn.disabled = true;
        payBtn.textContent = 'Подождите...';

        // Промокод необязателен: ждём его проверку, но оплату не блокируем, даже если код не подошёл.
        const customer = { name: name, phone: phone, email: email };
        if (promoInput && getEnteredPromoCode() && getEnteredPromoCode() !== appliedPromoCode) {
            (promoPending || applyPromoCode({ auto: true })).then(function () { submitPayment(customer); });
            return;
        }
        submitPayment(customer);
    }

    function submitPayment(customer) {
        if (!currentSession || selectedSeats.length === 0) {
            payBtn.textContent = 'Перейти к оплате';
            updatePayBtnState();
            showError('Выберите места');
            return;
        }

        const payload = {
                action: 'create_bcc_session',
                session_id: currentSession.id || currentSession.session_id,
                seats: selectedSeats.map(function (s) {
                    return {
                        identifier: s.identifier,
                        original_price: s.original_price,
                        gift_selected: !!s.gift_selected
                    };
                }),
                customer_name: customer.name,
                customer_phone: customer.phone,
                customer_email: customer.email,
                client_hold_token: clientHoldToken,
                promo_code: appliedPromoCode
            };
        if (cfg.csrfToken) {
            payload.csrf_token = cfg.csrfToken;
        }
        fetch(cfg.ajaxUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        })
            .then(r => r.json())
            .then(data => {
                payBtn.disabled = false;
                payBtn.textContent = 'Оплатить';
                if (!data.success) {
                    if (data.promo_error) {
                        resetAppliedPromo(data.message, 'error');
                        showError((data.message || 'Промокод не удалось применить.') + ' Сумма пересчитана — нажмите «Оплатить» ещё раз, чтобы продолжить без скидки.');
                        return;
                    }
                    showError(data.message || 'Ошибка создания платёжной сессии');
                    return;
                }
                logDebug('Server response', data);
                submitBccForm(data.action, data.fields);
            })
            .catch(() => {
                payBtn.disabled = false;
                payBtn.textContent = 'Оплатить';
                showError('Ошибка соединения с сервером');
            });
    }

    function logDebug(label, data) {
        const out = document.getElementById('bccDebugOutput');
        if (!out) return;
        const entry = document.createElement('div');
        entry.className = 'bcc-debug-entry';
        const time = new Date().toLocaleTimeString('ru-KZ');
        entry.innerHTML = '<strong>' + time + ' — ' + label + '</strong><pre>' +
            (typeof data === 'string' ? data : JSON.stringify(data, null, 2)) + '</pre>';
        out.appendChild(entry);
        out.scrollTop = out.scrollHeight;
    }

    function submitBccForm(action, fields) {
        logDebug('BCC request action', action);
        logDebug('BCC request fields', fields);

        const form = document.createElement('form');
        form.method = 'POST';
        form.action = action;
        // Открываем банк в текущем iframe, чтобы весь сценарий покупки
        // продолжался внутри виджета.
        form.target = '_self';
        form.style.display = 'none';

        for (const key in fields) {
            if (Object.prototype.hasOwnProperty.call(fields, key)) {
                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = key;
                input.value = fields[key];
                form.appendChild(input);
            }
        }

        document.body.appendChild(form);
        form.submit();
        // Не удаляем форму сразу, чтобы браузер успел начать навигацию
        setTimeout(function () {
            if (form.parentNode) form.parentNode.removeChild(form);
        }, 5000);
    }

    document.querySelectorAll('.btn-buy').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const sessionId = parseInt(this.getAttribute('data-session-id'), 10);
            openModal(sessionId);
        });
    });

    document.querySelector('.bcc-modal-close').addEventListener('click', closeModal);
    document.querySelector('.bcc-modal-backdrop').addEventListener('click', closeModal);

    if (buyBtn) {
        buyBtn.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            if (selectedSeats.length === 0) return;
            showStep('customer');
        });
    }

    if (payBtn) {
        payBtn.addEventListener('click', startPayment);
    }

    if (reserveBtn) {
        reserveBtn.addEventListener('click', function (event) {
            event.preventDefault();
            event.stopPropagation();
            reserveSelectedSeats();
        });
    }

    const backToSeats = document.getElementById('bccBackToSeats');
    if (backToSeats) {
        backToSeats.addEventListener('click', function () {
            showStep('seats');
        });
    }

    const zoomIn = document.getElementById('bccZoomIn');
    const zoomOut = document.getElementById('bccZoomOut');
    if (zoomIn) zoomIn.addEventListener('click', function (e) { e.preventDefault(); e.stopPropagation(); setZoom(0.2); });
    if (zoomOut) zoomOut.addEventListener('click', function (e) { e.preventDefault(); e.stopPropagation(); setZoom(-0.2); });

    // Кнопка сброса масштаба
    const resetZoomBtn = document.getElementById('bccResetZoom');
    if (resetZoomBtn) {
        resetZoomBtn.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            if (renderer && renderer.resetView) {
                renderer.resetView();
                currentZoom = 1;
                var internal = renderer.getInternal();
                if (internal && internal._fit) internal._fit._baseScale = internal._fit.scale || 1;
            }
        });
    }

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && modal.style.display === 'block') {
            closeModal();
        }
    });

    // Экспортируем для внешних вызовов (например, из iframe-виджета Тильды)
    window.openBccModal = openModal;
    // Ensure the Pay button state is correctly set on page load in case the script
    // runs after the user has already selected seats and set consent states.
    // The original script only updates the button when seats change or when the
    // modal is opened, but in some cases those events may not fire before the
    // user reaches the customer step. Calling `updatePayBtnState()` here
    // guarantees the button is disabled until both checkboxes are checked.
    updatePayBtnState();
 })();
