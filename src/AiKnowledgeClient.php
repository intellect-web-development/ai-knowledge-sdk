<?php

declare(strict_types=1);

namespace IWD\AiKnowledgeSdk;

use DateTimeImmutable;
use InvalidArgumentException;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use UnexpectedValueException;

/** Сервис определяет Customer по sub платформенного JWT. */
final readonly class AiKnowledgeClient
{
    public function __construct(
        private HttpClientInterface $httpClient,
        private string $baseUrl,
        private string $token,
    ) {
    }

    /** @return list<Note> Опубликованные заметки в порядке релевантности. */
    public function search(string $query, int $limit = 5): array
    {
        $response = $this->request('GET', 'search', ['query' => ['query' => $query, 'limit' => $limit]]);
        $items = $response['items'] ?? null;
        if (!is_array($items) || !array_is_list($items)) {
            throw new UnexpectedValueException('Ожидался список заметок.');
        }

        return array_map(fn (array $item): Note => $this->published($item, $item['score']), $items);
    }

    /** null, если опубликованной заметки нет или она принадлежит другому Customer. */
    public function read(string $id): ?Note
    {
        try {
            return $this->published($this->request('GET', $this->noteId($id)));
        } catch (ClientExceptionInterface $exception) {
            if (404 === $exception->getResponse()->getStatusCode()) {
                return null;
            }

            throw $exception;
        }
    }

    /** @param list<string> $tags */
    public function upsertDraft(string $key, string $title, string $body, array $tags, string $source): Note
    {
        if (1 !== preg_match('/\A[a-zA-Z0-9_.-]{1,128}\z/', $key) || '.' === $key || '..' === $key) {
            throw new InvalidArgumentException('Некорректный ключ заметки.');
        }

        return $this->mapNote($this->request('PUT', $key, [
            'json' => ['title' => $title, 'body' => $body, 'tags' => $tags, 'source' => $source],
        ]));
    }

    public function publish(string $id, int $version): Note
    {
        return $this->mapNote($this->request('POST', $this->noteId($id) . '/publish', [
            'json' => ['version' => $version],
        ]));
    }

    public function archive(string $id): Note
    {
        return $this->mapNote($this->request('POST', $this->noteId($id) . '/archive'));
    }

    private function noteId(string $id): string
    {
        if (1 !== preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i', $id)) {
            throw new InvalidArgumentException('Ожидался UUID заметки.');
        }

        return $id;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, array $options = []): array
    {
        $url = rtrim($this->baseUrl, '/') . '/api/sdk/notes/' . $path;
        $options['auth_bearer'] = $this->token;
        $options['max_redirects'] = 0;

        return $this->httpClient->request($method, $url, $options)->toArray();
    }

    /** @param array<string, mixed> $data */
    private function published(array $data, ?float $score = null): Note
    {
        $note = $this->mapNote($data, $score);
        if (Status::Published !== $note->status) {
            throw new UnexpectedValueException('Сервис вернул неопубликованную заметку.');
        }

        return $note;
    }

    /** @param array<string, mixed> $data */
    private function mapNote(array $data, ?float $score = null): Note
    {
        return new Note(
            id: $data['id'],
            key: $data['key'],
            title: $data['title'],
            body: $data['body'],
            tags: $data['tags'],
            source: $data['source'],
            status: Status::from($data['status']),
            version: $data['version'],
            createdAt: new DateTimeImmutable($data['createdAt']),
            updatedAt: new DateTimeImmutable($data['updatedAt']),
            score: $score,
        );
    }
}
