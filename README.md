# AI Knowledge SDK

PHP-клиент для поиска и публикации заметок в ai-knowledge. Требуется PHP 8.3 или новее.

После выпуска пакета установите его командой `composer require intellect-web-development/ai-knowledge-sdk`.
Пример регистрации в Symfony приведён в [services.yaml](examples/symfony/services.yaml).
Укажите адрес сервиса без `/api/sdk` в `AI_KNOWLEDGE_BASE_URL`. Передайте платформенный JWT системы
в `PLATFORM_SERVICE_TOKEN`. У системы должен быть включён активный Customer. Подробности в
`ai-knowledge/INTEGRATION.md` репозитория сервиса.

## Чтение

Для чата выдайте только `ai-knowledge:notes:read`. Вызывайте клиент в серверном адаптере продукта.

```php
use IWD\AiKnowledgeSdk\AiKnowledgeClient;
use Symfony\Component\HttpClient\HttpClient;

$client = new AiKnowledgeClient(HttpClient::create(), $baseUrl, $token);
$hits = $client->search('Как создать цель?', limit: 5);
if ([] !== $hits) {
    $note = $client->read($hits[0]->id);
}
```

Поиск возвращает список `Note` в порядке релевантности, по умолчанию до пяти результатов (допустимо 1–50).
Поле `score` заполнено только в поиске. Оба метода показывают последнюю публикацию своего Customer.
`read()` при HTTP 404 возвращает `null`, включая случай чужой заметки.

## Запись

Только доверенной интеграции с `ai-knowledge:notes:write` доступны следующие вызовы.

```php
$draft = $client->upsertDraft('goals.create', 'Как создать цель', $body, ['цели'], 'docs/goals');
$published = $client->publish($draft->id, $draft->version);
$archived = $client->archive($published->id);
```

Публикуйте только одобренную версию. Изменение черновика оставляет прошлую публикацию доступной до
нового подтверждения или архивации. Ключ стабилен в пределах Customer и допускает 1–128 символов
из набора `[a-zA-Z0-9_.-]` за исключением отдельных значений «.» и «..».

Ошибки HTTP, кроме 404 при чтении, и сетевые ошибки передаются вызывающему коду через исключения
Symfony HttpClient. Проверяйте статус ответа, в частности 401 (токен), 403 (доступ), 404 (нет записи),
409 (конфликт версии или состояния), 422 (валидация). Сбой сервиса нельзя считать пустой выдачей.

## Проверка

- `composer install` устанавливает зависимости. Ожидается код выхода 0.
- `vendor/bin/phpunit` запускает тесты без сети. Ожидается успешная проверка контракта SDK.
- `php examples/smoke.php` выполняйте только на тестовом стенде. Скрипт создаёт, публикует и архивирует
  тестовую заметку со случайным ключом. Архив остаётся в базе. Ожидается строка OK и код выхода 0.

Для последнего сценария задайте в окружении адрес сервиса, токен только для чтения и
`AI_KNOWLEDGE_CUSTOMER_CODE` (тот же код, что в sub), `OTHER_PLATFORM_SERVICE_TOKEN` другого
активного Customer с правом чтения, а также `AI_KNOWLEDGE_MCP_TOKEN` администратора ai-knowledge.
Не сохраняйте токены в репозитории.
