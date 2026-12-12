<?php

declare(strict_types=1);

namespace IWD\AiKnowledgeSdk\Tests;

use InvalidArgumentException;
use IWD\AiKnowledgeSdk\AiKnowledgeClient;
use IWD\AiKnowledgeSdk\Status;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface;
use UnexpectedValueException;

final class AiKnowledgeClientTest extends TestCase
{
    private const string ID = '98c74a1b-fbd1-443c-95ee-590f75c71fac';
    private const string PATH = 'https://knowledge.test/api/sdk/notes/';
    private const array CONTENT = [
        'title' => 'Создание цели', 'body' => 'Выберите проект.', 'tags' => ['цели'], 'source' => 'docs/goals',
    ];
    private const array NOTE = [
        ...self::CONTENT,
        'id' => self::ID, 'key' => 'project.goals', 'status' => 'published', 'version' => 2,
        'createdAt' => '2026-12-01T12:00:00+03:00', 'updatedAt' => '2026-12-02T12:00:00+03:00',
    ];

    public function testSearchSendsBearerAndPreservesRanking(): void
    {
        $query = 'цели & задачи';
        $response = new JsonMockResponse(['items' => [
            self::NOTE + ['score' => 0.91],
            ['id' => 'f7074911-54db-46b1-bba4-12844f8d347cd', 'score' => 0.41] + self::NOTE,
        ]]);
        $notes = $this->client($response)->search($query, 2);
        self::assertSame('GET', $response->getRequestMethod());
        self::assertSame(self::PATH . 'search?query=' . rawurlencode($query) . '&limit=2', $response->getRequestUrl());
        self::assertContains('Authorization: Bearer token', $response->getRequestOptions()['headers']);
        self::assertSame([0.91, 0.41], array_column($notes, 'score'));
        self::assertSame(self::ID, $notes[0]->id);
        self::assertSame(Status::Published, $notes[0]->status);
        self::assertSame(self::CONTENT['tags'], $notes[0]->tags);
    }

    public function testEmptySearch(): void
    {
        $response = new JsonMockResponse(['items' => []]);
        self::assertSame([], $this->client($response)->search('unknown'));
        self::assertSame(self::PATH . 'search?query=unknown&limit=5', $response->getRequestUrl());
    }

    public function testReadMapsPublishedVersion(): void
    {
        $response = new JsonMockResponse(self::NOTE);
        $note = $this->client($response)->read(self::ID);
        self::assertSame('GET', $response->getRequestMethod());
        self::assertSame(self::PATH . self::ID, $response->getRequestUrl());
        self::assertNotNull($note);
        self::assertNull($note->score);
        self::assertSame(self::NOTE['createdAt'], $note->createdAt->format(DATE_ATOM));
        self::assertSame(self::NOTE['updatedAt'], $note->updatedAt->format(DATE_ATOM));
        self::assertSame(self::NOTE['body'], $note->body);
        self::assertSame(self::NOTE['source'], $note->source);
    }

    public function testReadNotFound(): void
    {
        self::assertNull($this->client(new JsonMockResponse([], ['http_code' => 404]))->read(self::ID));
    }

    public function testReadFailsClosedOnDraft(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->client(new JsonMockResponse(['status' => 'draft'] + self::NOTE))->read(self::ID);
    }

    public function testSearchFailsClosedOnArchivedItem(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->client(new JsonMockResponse(['items' => [['status' => 'archived', 'score' => 1] + self::NOTE]]))->search('цели');
    }

    public function testDraftPublishArchive(): void
    {
        $draft = new JsonMockResponse(['status' => 'draft'] + self::NOTE);
        $publish = new JsonMockResponse(self::NOTE);
        $archive = new JsonMockResponse(['status' => 'archived'] + self::NOTE);
        $client = $this->client($draft, $publish, $archive);

        $note = $client->upsertDraft('project.goals', ...self::CONTENT);
        self::assertSame(Status::Draft, $note->status);
        self::assertSame('PUT', $draft->getRequestMethod());
        self::assertSame(self::PATH . 'project.goals', $draft->getRequestUrl());
        self::assertJsonStringEqualsJsonString(json_encode(self::CONTENT, JSON_THROW_ON_ERROR), $draft->getRequestOptions()['body']);

        self::assertSame(Status::Published, $client->publish($note->id, $note->version)->status);
        self::assertSame('POST', $publish->getRequestMethod());
        self::assertSame(self::PATH . self::ID . '/publish', $publish->getRequestUrl());
        self::assertJsonStringEqualsJsonString('{"version":2}', $publish->getRequestOptions()['body']);

        self::assertSame(Status::Archived, $client->archive($note->id)->status);
        self::assertSame('POST', $archive->getRequestMethod());
        self::assertSame(self::PATH . self::ID . '/archive', $archive->getRequestUrl());
    }

    public static function clientErrors(): iterable
    {
        foreach ([401, 403, 404, 409, 422] as $code) {
            yield (string) $code => [$code];
        }
    }

    #[DataProvider('clientErrors')]
    public function testWritePropagatesErrors(int $code): void
    {
        $this->expectException(ClientExceptionInterface::class);
        $this->expectExceptionCode($code);
        $this->client(new JsonMockResponse([], ['http_code' => $code]))->publish(self::ID, 2);
    }

    public function testReadPropagatesForbidden(): void
    {
        $this->expectException(ClientExceptionInterface::class);
        $this->expectExceptionCode(403);
        $this->client(new JsonMockResponse([], ['http_code' => 403]))->read(self::ID);
    }

    public function testFailedSearchDoesNotLookEmpty(): void
    {
        $this->expectException(ServerExceptionInterface::class);
        $this->client(new JsonMockResponse([], ['http_code' => 503]))->search('цели');
    }

    public function testRejectsDotSegment(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->client()->upsertDraft('..', ...self::CONTENT);
    }

    public function testRejectsInvalidId(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->client()->read('../search');
    }

    private function client(JsonMockResponse ...$responses): AiKnowledgeClient
    {
        return new AiKnowledgeClient(new MockHttpClient($responses), 'https://knowledge.test/', 'token');
    }
}
