# rasuvaeff/webhooks-pdo

[![Stable Version](https://poser.pugx.org/rasuvaeff/webhooks-pdo/v/stable)](https://packagist.org/packages/rasuvaeff/webhooks-pdo)
[![Total Downloads](https://poser.pugx.org/rasuvaeff/webhooks-pdo/downloads)](https://packagist.org/packages/rasuvaeff/webhooks-pdo)
[![Build](https://github.com/rasuvaeff/webhooks-pdo/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/webhooks-pdo/actions)
[![Static analysis](https://github.com/rasuvaeff/webhooks-pdo/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/webhooks-pdo/actions)
[![Psalm Level](https://shepherd.dev/github/rasuvaeff/webhooks-pdo/level.svg)](https://shepherd.dev/github/rasuvaeff/webhooks-pdo)
[![License](https://poser.pugx.org/rasuvaeff/webhooks-pdo/license)](https://packagist.org/packages/rasuvaeff/webhooks-pdo)

[English version](README.md)

Хранилища для [`rasuvaeff/webhooks`](https://github.com/rasuvaeff/webhooks)
поверх обычного соединения `PDO`: очередь доставок и одноразовые метки защиты
от повторов, на SQLite, MySQL, MariaDB и PostgreSQL, без слоя абстракции базы
данных и без фреймворка.

> Пользуетесь AI-ассистентом? В [llms.txt](llms.txt) лежит компактный справочник по API.

## Требования

- PHP 8.3+
- `ext-pdo` и драйвер вашей базы: `pdo_sqlite`, `pdo_mysql` или `pdo_pgsql`
- `rasuvaeff/webhooks` ^1.0
- SQLite 3.24+, MySQL 8.0+, MariaDB 10.6+ или PostgreSQL 9.5+

## Установка

```bash
composer require rasuvaeff/webhooks-pdo
```

## Использование

```php
use Rasuvaeff\Webhooks\ReplayGuard;
use Rasuvaeff\Webhooks\WebhookRetryPolicy;
use Rasuvaeff\WebhooksPdo\PdoNonceStorage;
use Rasuvaeff\WebhooksPdo\PdoWebhookDeliveryStorage;
use Rasuvaeff\WebhooksPdo\WebhookSchema;

$pdo = new PDO('pgsql:host=db;dbname=shop', 'shop', $password);

// один раз: создаёт обе таблицы и их индексы
WebhookSchema::create($pdo);

// отправляющая сторона: очередь доставок
$deliveries = new PdoWebhookDeliveryStorage($pdo);
$deliveries->save($delivery);

$policy = WebhookRetryPolicy::exponential();
$claimed = $deliveries->claimReady($now, $policy->readyThresholds($now), $policy->getMaxAttempts());

// принимающая сторона: каждая метка принимается один раз
$guard = new ReplayGuard(new PdoNonceStorage($pdo, $clock));
```

| Класс | Реализует | Дополнительно |
|---|---|---|
| `PdoWebhookDeliveryStorage` | `WebhookDeliveryStorage` | `deleteOlderThan(DateTimeImmutable $threshold, WebhookDeliveryStatus ...$statuses): int` |
| `PdoNonceStorage` | `NonceStorage` | `deleteOlderThan(DateTimeImmutable $threshold): int` |

Оба принимают соединение в режиме `PDO::ERRMODE_EXCEPTION` (по умолчанию с
PHP 8.0) и необязательное имя таблицы, можно `schema.table`.
`PdoNonceStorage` принимает ещё часы: он отмечает метку моментом её
добавления.

### Схема

Пакет не запускает миграций. `WebhookSchema` отдаёт готовые команды, а
выполняете вы их тем инструментом, которым уже пользуетесь:

```php
foreach (WebhookSchema::forDriver('mysql', 'webhook_deliveries', 'webhook_nonces') as $statement) {
    echo $statement, ";\n";
}
```

| Метод | Возвращает |
|---|---|
| `WebhookSchema::forDriver(string $driver, string $deliveryTable = 'webhook_deliveries', string $nonceTable = 'webhook_nonces')` | команды для `sqlite`, `mysql` (MySQL и MariaDB) или `pgsql` |
| `WebhookSchema::forConnection(PDO $pdo, ...)` | команды для базы, к которой подключено соединение |
| `WebhookSchema::create(PDO $pdo, ...)` | ничего; выполняет команды, падает, если таблица уже есть |

У таблиц те же колонки и индексы, что у таблиц из
`rasuvaeff/yii3-webhooks-db`. Обе пары хранилищ читают строки друг друга и
работают на таблицах друг друга, поэтому переход с одной на другую не требует
переноса данных.

Отличие одно и только на MySQL и MariaDB: `id` доставки и `nonce` здесь
имеют тип `varbinary`, а там `varchar`. При сравнении по умолчанию на обоих
серверах ключ `varchar` не различает регистр и диакритику, поэтому `d-A` и
`d-a` оказываются одной доставкой, а метка отклоняется как повтор другой.
Если ваши таблицы созданы тем пакетом, сделайте ключи двоичными:

```sql
ALTER TABLE webhook_deliveries MODIFY id varbinary(32) NOT NULL;
ALTER TABLE webhook_nonces MODIFY nonce varbinary(255) NOT NULL;
```

### Захват

`claimReady()` выбирает кандидатов, записывает аренду тем, кого ещё можно
захватить, и читает то, что отмечено его токеном. `UPDATE` повторяет условие
целиком, поэтому два воркера никогда не получают одну доставку. Если соперник
забрал всех кандидатов, выбор повторяется до 100 раз: пустой ответ означает,
что готовых доставок не было. Внутри вашей транзакции он повторяется до пяти
раз, потому что при REPEATABLE READ транзакция всё время видит одни и те же
строки: там пустой ответ может значить и то, что соперники успели раньше.

Захваченная доставка остаётся в статусе `pending`. Её аренда заканчивается,
когда воркер завершает доставку, отпускает её или когда истекает срок; тогда
её может захватить другой воркер, и записи опоздавшего ничего не меняют:
каждая запись захваченной копии несёт её токен в `WHERE`.

`save()`, `markDelivered()`, `markFailed()` и `releaseClaim()` возвращают,
состоялась ли запись. `false` значит, что хранилище её отбросило — захват
перехвачен или доставка уже не `pending`, — и заслуживает предупреждения в логе
воркера: получатель может увидеть этот вебхук дважды. Ответ не зависит от базы:
MySQL и MariaDB считают строки, которые `UPDATE` изменил, а не те, что он нашёл,
поэтому для `save()`, который ничего не меняет, хранилище проверяет захват
отдельным запросом, а не верит счётчику.

### Транзакции

Хранилища никогда не завершают транзакцию вызывающего.

На MySQL, MariaDB и PostgreSQL ни один вызов не открывает транзакцию. На
SQLite, где одна блокировка записи на всю базу, `claimReady()` идёт в
транзакции `BEGIN IMMEDIATE`, если у вызывающего нет своей, поэтому воркеры
ждут друг друга; задайте соединению время ожидания (`PDO::ATTR_TIMEOUT`).

Уже известная метка на PostgreSQL не является упавшей командой, поэтому
`add()` не обрывает открытую транзакцию вызывающего.

Открывайте транзакции через `PDO::beginTransaction()`. До PHP 8.4 PDO не
видит на SQLite транзакцию, начатую командой `BEGIN`, и хранилища её тоже не
видят.

### Объект PDO внутри фреймворка

Давайте хранилищу объект `\PDO` того соединения, через которое пишет ваш код:
`$connection->getNativeConnection()` в Doctrine DBAL,
`DB::connection()->getPdo()` в Laravel. Хранилище на другом соединении продолжит работать, но вне транзакции, открытой приложением.

Хранилище держит тот объект, с которым его создали, а фреймворк при
переподключении этот объект заменяет: Laravel — после потери соединения,
Doctrine DBAL — после `close()`. Хранилище, созданное до переподключения,
остаётся с соединением, которым фреймворк уже не пользуется. В коротком запросе
это не проявляется. В долгоживущем процессе — воркер очереди, Octane,
RoadRunner — не держите хранилище синглтоном: создавайте его на задачу или на
запрос (`scoped()` в контейнере Laravel) из объекта PDO, который соединение
держит в этот момент.

### Уборка

Само ничего не удаляется. Вызывайте оба метода по расписанию:

```php
$deliveries->deleteOlderThan($now->modify('-30 days'));
$nonces->deleteOlderThan($now->modify('-1 hour'));
```

Порог для меток должен быть старше допуска по времени у вашего
верификатора: метку, удалённую, пока её запрос ещё принимается, можно
повторить. Без статусов `deleteOlderThan()` у доставок удаляет завершённые:
`Delivered` и `Failed`.

### Ошибки

| Исключение | Когда |
|---|---|
| `InvalidArgumentException` | неверное имя таблицы, неподдерживаемый драйвер, соединение без исключений при ошибках, id, событие, адрес или метка с нулевым байтом на PostgreSQL |
| `Exception\InvalidDeliveryRowException` | строка таблицы не описывает доставку |
| `PDOException` | всё, о чём сообщает база, и запрос, который драйвер отклонил без ошибки |

Текст ошибки доставки исключения не вызывает: он приводится к тому, что вмещает
колонка. В PostgreSQL, MySQL и MariaDB всё, что не является верным UTF-8,
заменяется на U+FFFD, в PostgreSQL и нулевой байт, а в MySQL и MariaDB текст
обрезается до 65 535 байт.

## Безопасность

- Каждое значение уходит в базу связанным параметром. Имена таблиц —
  единственные идентификаторы из конфигурации: они проверяются по
  `/^[A-Za-z_]\w*(\.[A-Za-z_]\w*)?\z/` и берутся в кавычки.
- Имена таблиц — это конфигурация, а не пользовательский ввод. Не собирайте
  их из запроса.
- Метки сравниваются побайтно на каждой поддерживаемой базе, созданной через
  `WebhookSchema`. Колонка меток, не различающая регистр, отклоняет настоящие
  запросы; повтор она не пропускает.
- В таблице доставок лежат адреса и тексты ошибок, но не содержимое и не
  секреты. Текст ошибки всё же может цитировать ответ получателя; относитесь
  к таблице соответственно.
- Хранилища не меняют атрибуты соединения и не открывают своих соединений.

## Примеры

Исполняемые скрипты лежат в [`examples/`](examples/).

## Разработка

```bash
make build        # full gate: validate + normalize + require-checker + cs + psalm + test
make cs-fix
make psalm
make test
make mutation
```

`composer build` проверяет хранилища на SQLite в памяти. Набор Integration
по умолчанию идёт на файле SQLite, а на живом сервере — когда
`WEBHOOKS_TEST_DB` равно `mysql`, `mariadb` или `pgsql`:

```bash
docker run -d --name webhooks-mysql -p 3306:3306 -e MYSQL_DATABASE=webhooks -e MYSQL_ROOT_PASSWORD=webhooks mysql:8.4
docker run --rm --network host -v "$PWD":/app -w /app -e WEBHOOKS_TEST_DB=mysql \
  <php image with pdo_mysql and pdo_pgsql> vendor/bin/testo --suite=Integration
```

## Лицензия

BSD-3-Clause. См. [LICENSE.md](LICENSE.md).
