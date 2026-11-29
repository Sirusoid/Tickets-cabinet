# Handoff для другого агента

Этот файл предназначен для быстрого погружения нового разработчика или AI-агента в проект Tickets Cabinet.

## Проект

Tickets Cabinet — PHP-кабинет Алматинского театра «Жас сахна» им. Б. Омарова.

Основные домены:

- публичный сайт: `https://zhassahna.kz`;
- кабинет/backend: `https://cabinet.zhassahna.kz`;
- публичный iframe-виджет: используется внутри Tilda;
- BCC test endpoint: `https://test3ds.bcc.kz:5445/cgi-bin/cgi_link`.

## Стек

- PHP 8.4+;
- MariaDB/MySQL;
- PDO;
- Apache/Plesk;
- Composer;
- vanilla JavaScript и jQuery;
- Dompdf для PDF;
- Endroid QR Code для QR;
- PhpSpreadsheet для XLSX.

## Перед началом работы

1. Прочитать этот файл и `README.md`.
2. Для архитектуры открыть `FILE_STRUCTURE.md`.
3. Для деплоя открыть `INSTRUCTIONS.md` и `DEPLOY_NOTES.md`.
4. Проверить текущие незакоммиченные изменения перед редактированием.
5. Не откатывать изменения пользователя.
6. Не менять кассовый sale-flow без отдельного запроса.
7. Не импортировать полный SQL-дамп в production.

## Конфигурация

`config.php` читает переменные окружения с префиксом `ZHASSAHNA_`.

Обязательные переменные:

```dotenv
ZHASSAHNA_APP_ENV=production
ZHASSAHNA_DB_HOST=localhost
ZHASSAHNA_DB_PORT=3306
ZHASSAHNA_DB_NAME=...
ZHASSAHNA_DB_USER=...
ZHASSAHNA_DB_PASS=...
ZHASSAHNA_TICKET_PUBLIC_SECRET=...
```

Локальный `.env` находится в корне проекта и не должен попадать в Git, архив релиза или публичный web-доступ.

## BCC e-Commerce WEBVIEW — текущее состояние

- Production credentials настроены через настройки (`settings/payment.php`) и `config.php`.
- Исходящий MAC (подпись запроса к банку): реализован корректно, в файле `includes/payment/bcc.php` — функции `bcc_build_mac_string` / `bcc_sign`. Порядок полей зафиксирован для каждого `TRTYPE`, формат строки — `<len><value>` последовательно, ключ переводится через `hex2bin`/`pack("H*", ...)` → HMAC-SHA1 → uppercase HEX.
- Входящий MAC (валидация ответа от банка): **placeholder/TODO**. Функция `bcc_validate_response_signature` пока не валидирует подпись. Требуется реализация для production безопасности.

`ZHASSAHNA_TICKET_PUBLIC_SECRET` используется для подписей публичных ссылок на заказы/PDF. Нельзя менять его без плана миграции: старые ссылки перестанут работать.

## Вход и сессии

- `/index.php` направляет гостя на `/login.php`.
- Авторизованный пользователь попадает на `/dashboard.php` (роль `scanner` — на `/scanner.php`).
- `require_login()` находится в `includes/auth.php`.
- Сессия имеет HttpOnly/SameSite cookie и strict mode.
- ID сессии меняется после успешного входа.
- Проверяется `users.is_active`.
- Таймаут сессии настраивается через `security.session_idle_minutes`.
- Лимит входов настраивается через `security.max_login_attempts`.
- Logout выполняется POST-запросом с CSRF.

## Структура интерфейса

- `includes/header.php` — общий HTML head, верхняя sticky-шапка (`.admin-header`), кнопка переключения сайдбара `#sidebar-toggle` внутри `.brand` и текущий пользователь.
- `includes/sidebar.php` — основное меню (включая `Панель`, `Отчёты`, `Аналитика`, `Касса`, `Руководство кассира`, `Расписание`, `Спектакли`, `Билеты`, `Сканер QR`, `Промокоды`, `Возвраты`, `Клиенты`, `Актёры`, `Залы`, `Логи ошибок`, а для `admin` также `Возвраты BCC`, `Журнал действий`, `Тест email` и `Обслуживание`), подменю настроек и выход; на десктопе сворачивается в панельку с иконками (`68px`) и имеет центральную ручку `#sidebar-resize-handle` на правой границе (клик сворачивает/разворачивает, перетаскивание изменяет ширину `170–360px` с сохранением в `localStorage`); на экранах `<= 768px` автоматически сворачивается; внизу закреплены «Настройки» и «Выход», а для свёрнутого меню настроены быстрые подсказки (`80 мс`) и кнопки прокрутки вверх/вниз.
- `includes/footer.php` — общий JS, тосты и глобальные модалки.
- `includes/panel.php` — заголовок раздела.
- `dashboard.php` — компактная рабочая панель со сводкой продаж за сегодня и списком сегодняшних сеансов (использует `includes/reporting.php`; роль `scanner` перенаправляется на `/scanner.php`).
- `reports/sales.php` — подробный отчёт продаж (также поддерживает встроенный режим через `$reportsEmbedded`).
- `assets/css/admin.css` — стили интерфейса: sticky-шапка `.admin-header`, всегда видимая кнопка `.sidebar-toggle` (`display: inline-block`), фиксированный отступ `.admin-header .brand` (`margin-left: 12px`) и мобильное overlay-поведение сайдбара.

## Настройки

Страницы настроек:

- `settings/general.php` — общие параметры и режим обслуживания;
- `settings/interface.php` — интерфейс без preview витрины;
- `settings/tickets.php` — лимиты билетов и резервы;
- `settings/discounts.php` — типы билетов и размеры скидок для кассы;
- `settings/payment.php` — эквайринг;
- `settings/notifications.php` — callback/уведомления;
- `settings/email.php` — почта и письма с билетами;
- `settings/security.php` — парольная политика и безопасность сессий;
- `settings/users.php` — сотрудники;
- `settings/permissions.php` — роли и доступы.
- `admin/cashier_manual.php` — защищённое руководство кассира; доступ управляется правом `cashier_manual`.
- `admin/bcc_refunds.php` — админская страница возвратов по заказам BCC (включая отменённые/удалённые сеансы) с живым поиском, пагинацией и исключением из проблемных.
- `admin/maintenance.php` + `includes/maintenance_service.php` — админский раздел «Обслуживание»: автотесты (PHP, права, Dompdf, QR, PhpSpreadsheet, BCC/Email, целостность БД), резервные копии БД/настроек (`backups/`), безопасные очистки и оптимизация таблиц.

Все стандартные настройки сохраняются в таблице `settings` через `includes/settings_manager.php`.

Доступ к странице `admin/error_logs.php` управляется правом `error_logs` в матрице ролей.
Срок хранения задаётся ключом `system.error_log_retention_days`; автоматическую очистку выполняет `tools/cron_cleanup_error_logs.php`.

## Режим обслуживания

Ключи:

- `system.maintenance_enabled`;
- `system.maintenance_title`;
- `system.maintenance_message`.

Проверка работает в:

- `widget/afisha.php`;
- `tickets/widget.php`;
- `ajax/public_cash.php`;
- `ajax/public_payment.php`.

При включении публичная часть показывает вежливую страницу с сообщением вместо афиши/покупки, а AJAX не позволяет создавать новую публичную операцию.

## Окончание продаж (`sales_end_time`)

Поле «Окончание продаж» в `schedule/edit.php` хранится как `schedules.sales_end_time` (datetime). Если дата прошла, публичные запросы не находят сессию. Проверка `(s.sales_end_time IS NULL OR s.sales_end_time >= NOW())` присутствует в:

- `tickets/widget.php` — начальный поиск сессии (без фильтра, чтобы модалка открывалась);
- `ajax/public_cash.php` — список мест и бронирование;
- `ajax/public_payment.php` — создание BCC-сессии и проверка;
- `promo_codes.php` — проверка промокода.

При прошедшем `sales_end_time` виджет показывает модалку с названием спектакля **и датой/временем сеанса** в заголовке, скрывает канвас рассадки (обёртка `bccSeatmapWrapper` остаётся видимой) и выводит чёрное сообщение «Билетов на продажу нет» внутри обёртки (`#bccNoTicketsMsg`). При успешной загрузке сеанса канвас восстанавливается.

## Покупка и BCC

Покупка:

1. `tickets/widget.php` загружает iframe.
2. `assets/js/bcc-payment-modal.js` выбирает места и отправляет данные.
3. `ajax/public_payment.php` проверяет сеанс, лимиты, места и создаёт `payment_sessions`.
4. `includes/payment/bcc.php` формирует запрос BCC.
5. Банк возвращает пользователя в `payment/bcc/return.php`.
6. BCC отправляет callback в `payment/bcc/notify.php`.
7. `includes/payment/bcc_finalize.php` идемпотентно создаёт билеты, транзакцию и PDF.

Возврат:

- `ajax/public_refund.php`;
- `includes/payment/bcc_refund.php`;
- BCC `TRTYPE=14`.

Ошибки BCC и возвратов записываются в `error_logs` с очищенным контекстом без `P_SIGN` и данных карты. Пользовательские тосты показывают только короткий результат; подробности доступны в `admin/error_logs.php`.

Не менять порядок и идемпотентность финализатора без теста повторного callback.

## Данные о телефонах

Использовать функции из `includes/helper.php`:

- `customer_phone_digits()`;
- `normalize_customer_phone()`;
- `format_customer_phone()`.

Каноническое хранение: `+77772979723`.

Отображение: `+7 777 297 97 23`.

Поддерживаются вводы с `8`, `7`, `+7`, пробелами и скобками.

## Клиенты

- `customers/list.php` — таблица клиентов, фильтры, pagination и действия.
- `assets/js/customers_list.js` — live search, autocomplete, edit modal, delete modal.
- `ajax/customer.php` — list/get/create/update/delete.
- `customers/export_excel.php` — XLSX-файл клиентов.

Удаление использует общую footer-модалку. Редактирование использует модалку страницы. Все изменения клиента защищены CSRF.

## Отчёты и Excel

- `reports/sales.php` — расчёты выручки, скидок, оплат и возвратов.
- `reports/export_excel.php` — экспорт отчёта продаж.
- `tickets/export_excel.php` — экспорт билетов с фильтрами и итогами.
- `includes/excel.php` — loader PhpSpreadsheet.

PhpSpreadsheet установлен через Composer. Для XLSX требуется PHP extension `zip`.

## PDF

PDF хранится в каталоге проекта:

```text
uploads/tickets/
```

Главный helper:

```text
includes/pdf_helpers.php
```

Не возвращать путь PDF к родительскому `DOCUMENT_ROOT`: storage должен оставаться внутри проекта.

## Apache-защита

Корневой `.htaccess` запрещает доступ к:

- `.env`, `.git`, `.vscode`;
- `config.php`, `init.php`;
- `vendor/`, `includes/`, `sql/`, `logs/`, `tools/`, `tests/`, `cgi-bin/`, `backups/`;
- служебным install/diagnostic scripts;
- скриптам внутри `uploads/`.

При переносе на Nginx эти правила нужно заменить эквивалентными правилами конфигурации Nginx.

## Команды проверки

PHP lint:

```powershell
Get-ChildItem -Recurse -Filter *.php | ForEach-Object { php -l $_.FullName }
```

Composer:

```powershell
composer validate --no-check-publish
composer check-platform-reqs
```

Проверка XLSX:

```powershell
php -r "require 'vendor/autoload.php'; echo class_exists('PhpOffice\\PhpSpreadsheet\\Spreadsheet') ? 'ok' : 'missing';"
```

## UI изменения

- `includes/header.php`, `includes/sidebar.php`, `assets/css/admin.css`: шапка `.admin-header` сделана sticky; кнопка `#sidebar-toggle` находится внутри `.brand` в шапке и всегда видима (`display: inline-block`); отступ `.admin-header .brand` фиксирован (`12px`). На десктопе сайдбар сворачивается в узкую панельку с иконками (`68px`), а на середине его правой границы расположена кнопка `#sidebar-resize-handle` (клик — свернуть/развернуть, перетаскивание — плавно изменить ширину в диапазоне `170–360px`, с автосворачиванием при `< 125px`); состояние и ширина сохраняются в `localStorage`. На экранах `<= 768px` сайдбар автоматически сворачивается в скрытую overlay-шторку.
- `assets/js/tickets_list.js`: кнопка «Возврат» скрыта для билетов со статусом `used` («Использован») и для уже возвращённых билетов. Условие на строке 333: `if (!isRefunded && t.status !== 'used')`. Для статуса `cancelled` кнопка `disabled`, но видна.

## Известные ограничения

- BCC тестирование может быть недоступно из-за банковских лимитов/ошибок провайдера.
- Старые `cash_transactions` могут иметь исторически несовместимые единицы суммы; отчёт продаж считает истиной таблицу `tickets`.
- Старые телефоны клиентов могли быть сохранены без `+`; поиск и отображение поддерживают оба формата.
- Полный SQL dump не является безопасной production-миграцией.
- После изменения кода на сервере может потребоваться очистка OPcache.

## Правила для агента

- Перед изменением читать локальный код и ближайшие вызовы.
- Делать минимальные изменения в существующем стиле.
- После первого изменения выполнять узкую проверку.
- Не редактировать `vendor/` без крайней необходимости.
- Не показывать и не переносить реальные секреты в документацию.
- Не использовать destructive git-команды.
- После изменений сообщать список файлов и проверки.
