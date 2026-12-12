<?php

declare(strict_types=1);

use IWD\AiKnowledgeSdk\AiKnowledgeClient;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;

require dirname(__DIR__) . '/vendor/autoload.php';

function requiredEnv(string $name): string
{
    $value = getenv($name);
    if (false === $value || '' === trim($value)) {
        throw new RuntimeException('Не задана переменная ' . $name);
    }

    return $value;
}

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$url = rtrim(requiredEnv('AI_KNOWLEDGE_BASE_URL'), '/');
$customer = requiredEnv('AI_KNOWLEDGE_CUSTOMER_CODE');
$http = HttpClient::create(['max_redirects' => 0, 'timeout' => 10]);
$reader = new AiKnowledgeClient($http, $url, requiredEnv('PLATFORM_SERVICE_TOKEN'));
$other = new AiKnowledgeClient($http, $url, requiredEnv('OTHER_PLATFORM_SERVICE_TOKEN'));
$mcp = $http->withOptions([
    'auth_bearer' => requiredEnv('AI_KNOWLEDGE_MCP_TOKEN'),
    'headers' => ['Accept' => 'application/json, text/event-stream'],
]);
$init = $mcp->request('POST', $url . '/_mcp', ['json' => [
    'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
    'params' => [
        'protocolVersion' => '2025-03-26', 'capabilities' => new stdClass(),
        'clientInfo' => ['name' => 'ai-knowledge-smoke', 'version' => '1'],
    ],
]]);
$headers = ['MCP-Protocol-Version' => $init->toArray()['result']['protocolVersion']];
if (isset($init->getHeaders()['mcp-session-id'][0])) {
    $headers['Mcp-Session-Id'] = $init->getHeaders()['mcp-session-id'][0];
}
$mcp->request('POST', $url . '/_mcp', [
    'headers' => $headers,
    'json' => ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
])->getContent();

$call = static function (string $tool, array $arguments) use ($mcp, $url, $customer, $headers): array {
    static $id = 1;
    $rpc = $mcp->request('POST', $url . '/_mcp', [
        'headers' => $headers,
        'json' => [
            'jsonrpc' => '2.0', 'id' => ++$id, 'method' => 'tools/call',
            'params' => [
                'name' => 'ai_knowledge_note_' . $tool,
                'arguments' => ['customerCode' => $customer] + $arguments,
            ],
        ],
    ])->toArray();
    $result = $rpc['result'] ?? null;
    check(is_array($result) && !($result['isError'] ?? false), 'Ошибка MCP при вызове ' . $tool);

    return $result['structuredContent'] ?? json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
};

$query = 'проектирование' . bin2hex(random_bytes(4));
$fields = [
    'key' => 'smoke-' . bin2hex(random_bytes(8)),
    'title' => $query, 'body' => 'Первая редакция.', 'tags' => ['smoke'], 'source' => 'tests/smoke',
];
$draft = $call('upsert', $fields);
$id = $draft['id'];
try {
    check('draft' === $draft['status'], 'Ожидался черновик.');
    check(null === $reader->read($id), 'Черновик доступен по id.');
    check(!in_array($id, array_column($reader->search($query), 'id'), true), 'Черновик доступен в поиске.');
    try {
        $reader->upsertDraft(...(['body' => 'Нет прав.'] + $fields));
        throw new RuntimeException('Запись с токеном чтения разрешена.');
    } catch (ClientExceptionInterface $exception) {
        check(403 === $exception->getResponse()->getStatusCode(), 'При записи без прав ожидался HTTP 403.');
    }

    $publication = $call('publish', ['id' => $id, 'version' => $draft['version']]);
    check('published' === $publication['status'], 'Заметка не опубликована.');
    check($fields['body'] === $reader->read($id)?->body, 'Не удалось прочитать публикацию.');
    $hits = $reader->search(str_replace('проектирование', 'проекитрование', $query), 1);
    check(1 === count($hits) && $id === $hits[0]->id, 'Поиск с опечаткой не вернул публикацию первой.');
    check(null === $other->read($id), 'Другой Customer увидел публикацию по id.');
    check(!in_array($id, array_column($other->search($query), 'id'), true), 'Другой Customer нашёл публикацию.');

    $next = $call('upsert', ['body' => 'Новая редакция.'] + $fields);
    check($id === $next['id'] && 'draft' === $next['status'], 'Неверная редакция.');
    check($fields['body'] === $reader->read($id)?->body, 'Черновик заменил текст публикации.');
    check($fields['body'] === ($reader->search($query, 1)[0]->body ?? null), 'В поиске изменился текст публикации.');
} finally {
    $call('archive', ['id' => $id]);
}
check(null === $reader->read($id), 'После архивирования заметка доступна по id.');
check(!in_array($id, array_column($reader->search($query), 'id'), true), 'Архив виден в поиске.');
echo "OK — MCP, поиск с опечаткой, изоляция, запрет записи, редакции и архив.\n";
