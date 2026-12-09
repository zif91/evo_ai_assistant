# Почему MCP устроен так

Проверено 9 декабря 2026 года. Это развитие Clinic MCP: универсальная схема ресурсов вместо трёх типов клиники, публикация, частичная правка, собственная история и надёжные повторы.

## Первичные источники

- [Обзор протокола и современная модель metadata](https://modelcontextprotocol.io/specification/2026-07-28/basic/index).
- [Discovery](https://modelcontextprotocol.io/specification/2026-07-28/server/discover), [версии и совместимость](https://modelcontextprotocol.io/specification/2026-07-28/basic/versioning).
- [Tools: схемы, аннотации, structuredContent и ошибки](https://modelcontextprotocol.io/specification/2026-07-28/server/tools).
- [STDIO: разделение stdout/stderr, фрейминг и завершение](https://modelcontextprotocol.io/specification/2026-07-28/basic/transports/stdio).
- [Авторизация](https://modelcontextprotocol.io/specification/2026-07-28/basic/authorization): STDIO использует процессную границу доверия; сетевой сервер требует отдельного проектирования аутентификации.
- [Рекомендации по безопасности](https://modelcontextprotocol.io/docs/2026-07-28/tutorials/security/security_best_practices).
- [Исходники Evolution CE 3.1.31](https://github.com/evocms-community/evolution/tree/3.1.31): реальные модели SiteContent, дерево, права ролей/ресурсных групп и TV. `Core::hasPermission` в CLI безусловно возвращает true; поэтому сервер проверяет свежую роль из БД.

## Компоненты

```mermaid
flowchart LR
    Client[Codex / Claude / MCP client] -->|STDIO or SSH without PTY| Protocol
    Protocol -->|JSON Schema and scopes| Principal
    Principal -->|Fresh manager role and resource ACL| Content
    Content -->|One InnoDB transaction| CMS[Native Evolution models and TVs]
    Content --> Journal[Operation results and before/after versions]
    Remote[ChatGPT / remote MCP client] -->|HTTPS and OAuth PKCE| OAuth
    OAuth --> Protocol
```

`Protocol` не выбирает пользователя по недоверенным метаданным клиента. `Principal` восстанавливает синтетический контекст менеджера только на время вызова. `Content` реализует операции, а не произвольный универсальный execute. `Installer` не изменяет CMS-права и не публикует endpoint.

## Решения и компромиссы

- Современные запросы независимы от состояния соединения. Отдельно поддерживается legacy handshake; его состояние не используется для современных запросов.
- Прозрачные, небольшие tools с `inputSchema`, `outputSchema`, title, description и аннотациями. Сервер валидирует все используемые в своих входных схемах ограничения; не принимает сторонние схемы для исполнения. Схемы проверяются валидатором JSON Schema 2020-12 в тестах совместимости.
- Выдача только инструментов разрешённых scopes; авторизация повторяется при вызове, а не доверяет скрытию в списке.
- Отдельные инструменты публикации и корзины позволяют клиенту отдельно запросить подтверждение. MCP-аннотации не заменяют права и настройки одобрения клиента.
- Контент возвращается как данные, без запуска PHP/CMS-тегов. Нет универсального SQL, файлового браузера и редактора PHP-кода.
- Уникальный operation_id принадлежит пользователю; результат, версия и данные фиксируются одной транзакцией. Строка mutex сериализует короткие MCP-записи между процессами. Совместимость с редакторами менеджера защищается expected_version и блокировкой ресурса. Сторонний код, который пишет в БД без согласованных блокировок, может обойти стандартную координацию CMS; сервер не обещает распределённую транзакцию с внешними плагинами.
- Собственные before/after версии позволяют работать без установленного Resource Versions. История всех manager saves остаётся обязанностью Resource Versions.
- STDIO работает без новых PHP-зависимостей и открытых портов; SSH подходит серверу с CLI-доступом. Для shared-хостинга и ChatGPT добавлен Streamable HTTP через маршруты Evolution с собственным OAuth AS: DCR, PKCE S256, явное согласие менеджера, ограничение scopes/roots и отзыв доступа.
- Issuer/resource задаются администратором, а не вычисляются из Host. Каждое разрешение и токен привязаны к этой установке; изменение канонического URL требует нового подключения.
- DCR вместо CIMD позволяет обойти загрузку недоверенных metadata URL и связанный SSRF. Метод явно объявлен в metadata и поддерживается ChatGPT. Не заявляем поддержку CIMD или confidential/private_key_jwt клиентов.
- Refresh rotation и хранение хешей уменьшают последствия утечки БД. Одинаковая роль и ресурсные ACL проверяются для локального процесса и OAuth identity. История версий содержит контент, поэтому сама БД и её резервные копии требуют обычной защиты CMS.
- Официальная инструкция ChatGPT: [OAuth и PKCE](https://developers.openai.com/plugins/build/auth). В ней описаны DCR/public client, discovery и согласование scopes.

## Что проверяется

PHP-набор использует реальные модели и миграции Evolution CE 3.1.31 с изолированной SQLite, проверяет типы и права, записи, нулевые TV, SHA-версии, идемпотентность, публикацию, корзину и откат. Отдельные smoke стандартным Python MCP SDK запускают установленный сервер по STDIO и по HTTPS с локальным доверенным тестовым сертификатом, реальной формой согласия менеджера и настоящей MySQL; проверяются фрейминг, открытие/закрытие, схемы и цикл записей. Современный протокол дополнительно проверяется против опубликованной JSON Schema.

Не объявляются поддержанными функции или транспорты, которые не реализованы. Подключение в пользовательском приложении остаётся отдельной проверкой от успешного вызова стандартным SDK.
