<?php

declare(strict_types=1);

namespace Files;

use Files\Exception\ApiBadResponseException;
use Files\Exception\ApiConnectException;
use Files\Exception\ApiConnectionException;
use Files\Exception\ApiException;
use Files\Exception\ApiRequestException;
use Files\Exception\ApiServerException;
use Files\Exception\BadRequestException;
use Files\Exception\FilesException;
use Files\Exception\InvalidParameterException;
use Files\Exception\MissingParameterException;
use Files\Exception\NotFoundException;
use Files\Exception\NotImplementedException;
use Files\Model\ApiKey;
use Files\Model\Bundle;
use Files\Model\File;
use Files\Model\FileUploadPart;
use Files\Model\Folder;
use Files\Test\UnboundTransportGuard;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Stream;
use PHPUnit\Framework\TestCase;

class ApiTest extends TestCase
{
    use UnboundTransportGuard;

    public function testTransferConnectionErrorsHideSignedUrls()
    {
        $url = 'https://transfer.example.test/private-part?X-Amz-Credential=credential&X-Amz-Signature=signature';
        $originalRetries = Files::$maxNetworkRetries;
        $originalMinDelay = Files::$minNetworkRetryDelay;
        $originalMaxDelay = Files::$maxNetworkRetryDelay;
        $originalLogLevel = Files::$logLevel;
        $originalHandler = Files::getHandler();
        $originalOutput = Logger::getOutputStream();
        Files::$maxNetworkRetries = 1;
        Files::$minNetworkRetryDelay = 0;
        Files::$maxNetworkRetryDelay = 0;

        try {
            foreach ([LogLevel::INFO, LogLevel::DEBUG] as $level) {
                foreach (['PUT', 'GET'] as $method) {
                    $output = fopen('php://memory', 'w+');
                    Logger::setOutputStream($output);
                    Files::$logLevel = $level;
                    $error = new \GuzzleHttp\Exception\ConnectException(
                        'cURL error 7: Failed to connect for ' . $url,
                        new Request($method, $url)
                    );
                    $mock = new MockHandler([$error, $error]);
                    Files::setHandler($mock);

                    try {
                        if ($method === 'PUT') {
                            Api::sendFile($url, $method, 'part');
                        } else {
                            Api::sendRequest($url, $method);
                        }
                        $this->fail('Expected a transfer error');
                    } catch (\Files\Exception\ApiConnectException $caught) {
                        $this->assertNotFalse(strpos($caught->getMessage(), 'cURL error 7'));
                        foreach (['transfer.example.test', 'private-part', 'credential', 'signature'] as $secret) {
                            $this->assertFalse(strpos($caught->getMessage(), $secret));
                        }
                    }
                    $this->assertCount(0, $mock);
                    rewind($output);
                    $logs = stream_get_contents($output);
                    if ($level === LogLevel::INFO) {
                        $this->assertFalse(strpos($logs, $url));
                    } else {
                        $this->assertNotFalse(strpos($logs, $url));
                    }
                    fclose($output);
                }
            }
        } finally {
            Files::$maxNetworkRetries = $originalRetries;
            Files::$minNetworkRetryDelay = $originalMinDelay;
            Files::$maxNetworkRetryDelay = $originalMaxDelay;
            Files::$logLevel = $originalLogLevel;
            Files::setHandler($originalHandler);
            Logger::setOutputStream($originalOutput);
        }
    }

    public function testListApiKeys()
    {
        Files::setApiKey('test-key');
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'application/json', 'X-Files-Cursor' => '1234'], '[{"id": 1},{"id": 2}]'),
            new Response(200, ['Content-Type' => 'application/json'], '[{"id": 3},{"id": 4}]')
        ]);
        Files::setHandler($mock);

        $items = ApiKey::all(['per_page' => 2]);

        $this->assertEquals(count($items), 4);
        $this->assertEquals($items[0]->id, 1);
        $this->assertEquals($items[1]->id, 2);
        $this->assertEquals($items[2]->id, 3);
        $this->assertEquals($items[3]->id, 4);
    }

    public function testAutoPaginationReadsTheCursorHeaderInAnyCase()
    {
        Files::setApiKey('test-key');
        foreach (['x-files-cursor', 'X-FILES-CURSOR'] as $header) {
            $mock = new MockHandler([
                new Response(200, ['Content-Type' => 'application/json', $header => '1234'], '[{"id": 1},{"id": 2}]'),
                new Response(200, ['Content-Type' => 'application/json'], '[{"id": 3}]')
            ]);
            Files::setHandler($mock);

            $items = ApiKey::all(['per_page' => 2]);

            $this->assertCount(0, $mock, $header);
            $this->assertSame([1, 2, 3], array_map(function ($item) {
                return $item->id;
            }, $items), $header);
            parse_str($mock->getLastRequest()->getUri()->getQuery(), $query);
            $this->assertSame('1234', $query['cursor'], $header);
        }
    }

    public function testMemberOperationAnsweredWithAnArrayReturnsItsModels()
    {
        Files::setApiKey('test-key');
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], '[{"ref": "put-1", "part_number": 1}, {"ref": "put-1", "part_number": 2}]'),
        ]);
        Files::setHandler($mock);

        $parts = (new File(['path' => 'folder/a.bin']))->beginUpload(['parts' => 2]);

        $this->assertSame('/api/rest/v1/file_actions/begin_upload/folder%2Fa.bin', $mock->getLastRequest()->getUri()->getPath());
        $this->assertTrue(is_array($parts));
        $this->assertCount(2, $parts);
        foreach ([1, 2] as $index => $number) {
            $this->assertInstanceOf(FileUploadPart::class, $parts[$index]);
            $this->assertSame('put-1', $parts[$index]->getRef());
            $this->assertSame($number, $parts[$index]->getPartNumber());
        }
    }

    public function testNoResponse()
    {
        Files::setApiKey('test-key');
        $mock = new MockHandler([
            new Response(200, [], ''),
        ]);
        Files::setHandler($mock);

        $bundle = new Bundle(['id' => 1]);

        $this->assertNull($bundle->share());
    }

    public function testEmptyResponse()
    {
        Files::setApiKey('test-key');
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], '[]'),
        ]);
        Files::setHandler($mock);

        $items = ApiKey::all();

        $this->assertEquals(count($items), 0);
    }

    public function testBadGateway()
    {
        Files::setApiKey('test-key');
        $mock = new MockHandler([
            new Response(502, [], '<html><head><title>502 Bad Gateway</title></head><body><center><h1>502 Bad Gateway</h1></center><hr><center>files.com</center></body></html>')
        ]);
        Files::setHandler($mock);

        $this->expectException(ApiServerException::class);
        $this->expectExceptionCode(502);
        $this->expectExceptionMessage('Bad Gateway');
        ApiKey::all();
    }

    public function testRequestException()
    {
        Files::setApiKey('test-key');
        $error = 'cURL error 60: SSL certificate problem: unable to get local issuer certificate';
        $mock = new MockHandler([
            new RequestException($error, new Request('GET', '/api_keys'))
        ]);
        Files::setHandler($mock);

        $this->expectException(ApiRequestException::class);
        $this->expectExceptionCode(0);
        $this->expectExceptionMessage($error);
        ApiKey::all();
    }

    public function testRegionMismatch()
    {
        Files::setApiKey('test-key');
        $mock = new MockHandler([
            new Response(403, [], '{
        "data": {
          "host": "test.host"
        },
        "error": "You have connected to a URL that has different security settings than those required for your site.",
        "http-code": 403,
        "title": "Lockout Region Mismatch",
        "type": "not-authenticated/lockout-region-mismatch"
      }')
        ]);
        Files::setHandler($mock);

        try {
            ApiKey::all([], ['region_relocation' => false]);
            $this->fail('Expected exception was not thrown');
        } catch (\Files\Exception\NotAuthenticated\LockoutRegionMismatchException $error) {
            $this->assertEquals($error->getError(), 'You have connected to a URL that has different security settings than those required for your site.');
            $this->assertEquals($error->getType(), 'not-authenticated/lockout-region-mismatch');
            $this->assertEquals($error->getTitle(), 'Lockout Region Mismatch');
            $this->assertEquals($error->getData()->host, 'test.host');
            $this->assertEquals($error->getHttpCode(), 403);
        }
    }

    // A method without parameters uses its options for its request rather than sending them as request parameters.
    public function testParameterlessOperationsUsePerCallOptionsForTheRequest()
    {
        Files::setApiKey('test-key');
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], '{"id": 5}'),
        ]));
        $stack->push(Middleware::history($history));
        Files::setHandler($stack);

        $apiKey = ApiKey::findCurrent([], ['api_key' => 'per-call-key', 'workspace_id' => 456]);

        $this->assertSame(5, $apiKey->id);
        $this->assertCount(1, $history);
        $request = $history[0]['request'];
        $this->assertSame('', $request->getUri()->getQuery());
        $this->assertSame('per-call-key', $request->getHeaderLine('X-FilesAPI-Key'));
        $this->assertSame('456', $request->getHeaderLine('X-Files-Workspace-Id'));
    }

    public function clientErrorResponses()
    {
        $errorObject = function ($type) {
            return json_encode(['type' => $type, 'error' => 'sentinel']);
        };

        return [
            'group type' => [400, $errorObject('bad-request'), BadRequestException::class],
            'error object in an array' => [404, '[' . $errorObject('not-found') . ']', NotFoundException::class],
            'unknown type' => [422, $errorObject('bad-request/not-a-real-error'), ApiException::class],
            'type of an SDK exception' => [400, $errorObject('configuration'), ApiException::class],
            'malformed type' => [400, $errorObject('Not Found!'), ApiException::class],
            'missing type' => [400, '{"error": "sentinel"}', ApiException::class],
            'null type' => [400, $errorObject(null), ApiException::class],
            'blank type' => [400, $errorObject(''), ApiException::class],
            'numeric type' => [400, $errorObject(404), ApiException::class],
            'boolean type' => [400, $errorObject(true), ApiException::class],
            'object type' => [400, $errorObject(['name' => 'not-found']), ApiException::class],
            'JSON null' => [400, 'null', ApiBadResponseException::class],
            'empty array' => [400, '[]', ApiBadResponseException::class],
            'array without an object' => [400, '["sentinel"]', ApiBadResponseException::class],
            'JSON string' => [400, '"sentinel"', ApiBadResponseException::class],
            'malformed JSON' => [400, '{"type": "not-found", ', ApiBadResponseException::class],
            'empty body' => [404, '', ApiBadResponseException::class],
            'HTML at 403' => [403, '<html>Forbidden</html>', ApiBadResponseException::class],
        ];
    }

    /**
     * @dataProvider clientErrorResponses
     */
    public function testClientErrorResponsesAreClassifiedByTheirBody($status, $body, $expectedClass)
    {
        Files::setApiKey('test-key');
        Files::setHandler(new MockHandler([new Response($status, ['Content-Type' => 'application/json'], $body)]));

        try {
            ApiKey::all();
            $this->fail('Expected exception was not thrown');
        } catch (FilesException $error) {
            $this->assertSame($expectedClass, get_class($error));
            $this->assertSame($status, $error->getCode());
            $this->assertNotFalse(strpos($error->getMessage(), "GET request failed with HTTP $status"));
            $this->assertFalse(strpos($error->getMessage(), 'sentinel'));
        }

        if ($error instanceof ApiException) {
            $this->assertNotInstanceOf(ApiConnectionException::class, $error);
            $sent = json_decode($body);
            $sent = is_array($sent) ? $sent[0] : $sent;
            $this->assertSame('sentinel', $error->getError());
            $this->assertEquals(isset($sent->type) ? $sent->type : null, $error->getType());
            foreach (['getDetail', 'getErrors', 'getHttpCode', 'instance', 'modelErrors', 'getTitle', 'getData'] as $getter) {
                $this->assertNull($error->$getter());
            }
        } else {
            $this->assertInstanceOf(ApiConnectionException::class, $error);
        }
    }

    public function serverErrorResponses()
    {
        return [
            'a Files.com error object' => [503, '{"type": "service-unavailable", "error": "sentinel"}'],
            'an error object in an array' => [503, '[{"type": "service-unavailable", "error": "sentinel"}]'],
            'HTML' => [502, '<html>sentinel</html>'],
            'an empty body' => [500, ''],
        ];
    }

    /**
     * @dataProvider serverErrorResponses
     */
    public function testEveryServerErrorResponseIsAnApiServerException($status, $body)
    {
        Files::setApiKey('test-key');
        Files::setHandler(new MockHandler([new Response($status, ['Content-Type' => 'application/json'], $body)]));

        try {
            ApiKey::all();
            $this->fail('Expected exception was not thrown');
        } catch (ApiServerException $error) {
            $this->assertSame(ApiServerException::class, get_class($error));
            $this->assertInstanceOf(ApiConnectionException::class, $error);
            $this->assertSame($status, $error->getCode());
            $this->assertNotFalse(strpos($error->getMessage(), "GET request failed with HTTP $status"));
            $this->assertFalse(strpos($error->getMessage(), 'sentinel'));
        }
    }

    public function responsesEchoingASignedUrl()
    {
        $url = 'https://download.example.test/file?secret=SYNTHETIC-SECRET';

        return [
            'typed error object' => [404, json_encode(['type' => 'not-found', 'error' => $url]), NotFoundException::class, $url],
            'error object without a type' => [400, json_encode(['error' => $url]), ApiException::class, $url],
            'HTML page' => [400, "<html>bad response from $url</html>", ApiBadResponseException::class, null],
            'server error page' => [502, "<html>bad response from $url</html>", ApiServerException::class, null],
            'echo cut off by a summary' => [500, str_repeat(' ', 90) . $url, ApiServerException::class, null],
        ];
    }

    /**
     * @dataProvider responsesEchoingASignedUrl
     */
    public function testHttpErrorMessagesQuoteNeitherTheResponseNorTheRequestUrl($status, $body, $class, $errorField)
    {
        $url = 'https://download.example.test/file?secret=SYNTHETIC-SECRET';
        $originalLogLevel = Files::$logLevel;
        $originalOutput = Logger::getOutputStream();
        $log = fopen('php://memory', 'w+');
        Logger::setOutputStream($log);
        Files::$logLevel = LogLevel::DEBUG;
        Files::setHandler(new MockHandler([new Response($status, [], $body)]));

        try {
            Api::sendRequest($url, 'GET');
            $this->fail('Expected exception was not thrown');
        } catch (FilesException $caught) {
            foreach ([$caught->getMessage(), (string) $caught] as $shown) {
                $this->assertFalse(strpos($shown, 'SYNTHETIC-SECRET'), $shown);
                $this->assertFalse(strpos($shown, 'download.example'), $shown);
            }
            $this->assertNull($caught->getPrevious());
            $this->assertSame($class, get_class($caught));
            $this->assertSame($status, $caught->getCode());
            $this->assertNotFalse(strpos($caught->getMessage(), "GET request failed with HTTP $status"));
            if ($errorField !== null) {
                $this->assertSame($errorField, $caught->getError());
            }
        } finally {
            Files::$logLevel = $originalLogLevel;
            Logger::setOutputStream($originalOutput);
        }

        // DEBUG logging deliberately keeps the full request URL.
        rewind($log);
        $this->assertNotFalse(strpos(stream_get_contents($log), $url));
        fclose($log);
    }

    // cURL writes a response's body into the sink it was given, which can be a stream the SDK cannot read; an error
    // response is then classified without its body, and one that can be read is classified by it.
    public function testAnErrorResponseIsReadOnlyFromABodyThatCanBeRead()
    {
        $path = tempnam(sys_get_temp_dir(), 'files-error-body');
        $bodies = [
            'a stream open for writing only' => [function () use ($path) {
                return new Stream(fopen($path, 'wb'));
            }, ApiBadResponseException::class],
            'a stream that can be read' => [function () {
                $stream = new Stream(fopen('php://temp', 'w+'));
                $stream->write('{"type": "not-found", "error": "sentinel"}');
                $stream->rewind();
                return $stream;
            }, NotFoundException::class],
        ];

        try {
            foreach ($bodies as $case => list($body, $class)) {
                Files::setHandler(function ($request, array $options) use ($body) {
                    return Create::promiseFor(new Response(404, ['Content-Type' => 'application/json'], $body()));
                });

                try {
                    Api::sendRequest('https://download.example.test/file', 'GET');
                    $this->fail('Expected exception was not thrown: ' . $case);
                } catch (FilesException $error) {
                    $this->assertSame($class, get_class($error), $case);
                    $this->assertSame(404, $error->getCode(), $case);
                }
            }
        } finally {
            unlink($path);
        }
    }

    // Guzzle 7 prints a transport error's request URL with its password masked, which is hidden as well.
    public function testTransferErrorsHideAUrlPrintedWithItsPasswordMasked()
    {
        $url = 'https://transfer-user:transfer-pass@transfer.example.test/private-part?X-Amz-Signature=signature';
        $printed = 'https://transfer-user:***@transfer.example.test/private-part?X-Amz-Signature=signature';
        $originalRetries = Files::$maxNetworkRetries;
        $originalHandler = Files::getHandler();
        Files::$maxNetworkRetries = 0;

        try {
            foreach (['PUT', 'GET'] as $method) {
                $error = new ConnectException('cURL error 7: Failed to connect for ' . $printed, new Request($method, $url));
                Files::setHandler(new MockHandler([$error]));

                try {
                    if ($method === 'PUT') {
                        Api::sendFile($url, $method, 'part');
                    } else {
                        Api::sendRequest($url, $method);
                    }
                    $this->fail('Expected a transfer error');
                } catch (ApiConnectException $caught) {
                    $this->assertNotFalse(strpos($caught->getMessage(), 'cURL error 7'), $method);
                    foreach (['transfer-user', 'transfer-pass', 'transfer.example.test', 'private-part', 'signature'] as $secret) {
                        $this->assertFalse(strpos($caught->getMessage(), $secret), $method);
                    }
                }
            }
        } finally {
            Files::$maxNetworkRetries = $originalRetries;
            Files::setHandler($originalHandler);
        }
    }

    public function nextCursorHeaders()
    {
        return [
            'X-Files-Cursor-Next, in any case' => [['x-files-cursor-next' => 'next-2'], ['next-2']],
            'X-Files-Cursor-Next rather than X-Files-Cursor' => [
                ['X-Files-Cursor-Next' => 'next-2', 'X-Files-Cursor' => 'legacy-2'], ['next-2'],
            ],
            'an empty X-Files-Cursor-Next, ending the list' => [
                ['X-Files-Cursor-Next' => '', 'X-Files-Cursor' => 'legacy-2'], [],
            ],
            'X-Files-Cursor without X-Files-Cursor-Next' => [['X-FILES-CURSOR' => 'legacy-2'], ['legacy-2']],
            'the opaque cursor 0' => [['X-Files-Cursor-Next' => '0'], ['0']],
        ];
    }

    /**
     * @dataProvider nextCursorHeaders
     */
    public function testAutoPaginationFollowsTheNextCursorHeaderWheneverItIsPresent($headers, $followed)
    {
        Files::setApiKey('test-key');
        $history = [];
        $responses = [new Response(200, $headers + ['Content-Type' => 'application/json'], '[{"id": 1}]')];
        foreach ($followed as $index => $cursor) {
            $responses[] = new Response(200, ['Content-Type' => 'application/json'], json_encode([['id' => $index + 2]]));
        }
        // The page that following any other cursor would reach.
        $responses[] = new Response(200, ['Content-Type' => 'application/json'], '[{"id": 99}]');
        $mock = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        Files::setHandler($stack);

        $items = ApiKey::all(['per_page' => 1], ['api_key' => 'per-call-key', 'workspace_id' => 456]);

        $this->assertSame(range(1, count($followed) + 1), array_map(function ($apiKey) {
            return $apiKey->id;
        }, $items));
        $expected = [['per_page' => '1']];
        foreach ($followed as $index => $cursor) {
            $expected[] = ['per_page' => '1', 'cursor' => $cursor, 'page' => (string) ($index + 2)];
        }
        $this->assertSame($expected, array_map(function ($transaction) {
            parse_str($transaction['request']->getUri()->getQuery(), $query);
            return $query;
        }, $history));
        foreach ($history as $transaction) {
            $this->assertSame('per-call-key', $transaction['request']->getHeaderLine('X-FilesAPI-Key'));
            $this->assertSame('456', $transaction['request']->getHeaderLine('X-Files-Workspace-Id'));
        }
        $this->assertCount(1, $mock);
    }

    // A response with X-Files-Cursor-Next but no value at all, as a PSR-7 implementation can report it, is a list's last
    // page, whatever an older X-Files-Cursor says; without X-Files-Cursor-Next, X-Files-Cursor is followed. Header names
    // match in any case.
    public function testAPresentNextCursorHeaderWithoutAValueEndsTheList()
    {
        $headers = ['x-FILES-cursor-NEXT' => [], 'X-Files-Cursor' => ['stale-cursor']];

        $this->assertNull(Api::nextCursor((object) ['status' => 200, 'headers' => $headers, 'data' => []]));
        $this->assertSame('stale-cursor', Api::nextCursor((object) [
            'status' => 200,
            'headers' => ['X-Files-Cursor' => ['stale-cursor']],
            'data' => [],
        ]));
    }

    public function repeatedCursors()
    {
        return [
            'the cursor it was sent' => [[], ['A', 'A'], 2],
            'an earlier cursor' => [[], ['A', 'B', 'A'], 3],
            'the starting cursor' => [['cursor' => 'S'], ['S'], 1],
            'the opaque cursor 0, again' => [[], ['0', '0'], 2],
        ];
    }

    /**
     * @dataProvider repeatedCursors
     */
    public function testAutoPaginationStopsAtACursorTheListAlreadySent($params, $cursors, $requests)
    {
        Files::setApiKey('test-key');
        $responses = [];
        foreach ($cursors as $id => $cursor) {
            $responses[] = new Response(200, ['X-Files-Cursor-Next' => $cursor], json_encode([['id' => $id]]));
        }
        // One more page than the list should reach, so repeating the cycle would show.
        $responses[] = new Response(200, [], '[{"id": 99}]');
        $mock = new MockHandler($responses);
        Files::setHandler($mock);

        try {
            ApiKey::all($params);
            $this->fail('Expected exception was not thrown');
        } catch (ApiBadResponseException $error) {
            $this->assertNotFalse(strpos($error->getMessage(), 'already returned'));
        }
        $this->assertCount(count($responses) - $requests, $mock);
    }

    public function malformedPagesWithACursor()
    {
        return [
            'the first page' => [['null'], 1],
            'a later page' => [['[{"id": 1}]', '{"id": 2}'], 2],
        ];
    }

    /**
     * @dataProvider malformedPagesWithACursor
     */
    public function testAutoPaginationRejectsAPageThatIsNotAListBeforeFollowingItsCursor($bodies, $requests)
    {
        Files::setApiKey('test-key');
        $responses = [];
        foreach ($bodies as $page => $body) {
            $responses[] = new Response(200, ['X-Files-Cursor' => "cursor-$page"], $body);
        }
        // The page that following the malformed page's cursor would request.
        $responses[] = new Response(200, [], '[]');
        $mock = new MockHandler($responses);
        Files::setHandler($mock);

        try {
            ApiKey::all();
            $this->fail('Expected exception was not thrown');
        } catch (ApiBadResponseException $error) {
            $this->assertSame(200, $error->getCode());
        }
        $this->assertCount(count($responses) - $requests, $mock);
    }

    public function testUsesConfiguredWorkspaceId()
    {
        Files::setApiKey('test-key');
        Files::setWorkspaceId(123);

        $history = [];
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], '[]')
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        Files::setHandler($stack);

        Folder::listFor('/');

        $this->assertCount(1, $history);
        $request = $history[0]['request'];
        $this->assertEquals('123', $request->getHeaderLine('X-Files-Workspace-Id'));

        Files::setWorkspaceId(null);
    }

    public function testUsesPerCallWorkspaceId()
    {
        Files::setApiKey('test-key');
        Files::setWorkspaceId(123);

        $history = [];
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], '[]')
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        Files::setHandler($stack);

        Folder::listFor('/', [], ['workspace_id' => 456]);

        $this->assertCount(1, $history);
        $request = $history[0]['request'];
        $this->assertEquals('456', $request->getHeaderLine('X-Files-Workspace-Id'));

        Files::setWorkspaceId(null);
    }

    public function testAllowsPerCallWorkspaceIdToBeCleared()
    {
        Files::setApiKey('test-key');
        Files::setWorkspaceId(123);

        $history = [];
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], '[]')
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        Files::setHandler($stack);

        Folder::listFor('/', [], ['workspace_id' => null]);

        $this->assertCount(1, $history);
        $request = $history[0]['request'];
        $this->assertFalse($request->hasHeader('X-Files-Workspace-Id'));

        Files::setWorkspaceId(null);
    }

    // The one credential an API request carries among X-FilesAPI-Auth and X-FilesAPI-Key: a session_id option before
    // an api_key option, an api_key option in place of the configured session as well as the configured key, and
    // without either the configured session before the configured key. An option that PHP reads as false is ignored.
    // Given a credential option, a header of either name in the headers option, in any case, is not sent; without
    // one, the headers option is sent as it was. Other headers are sent as given, and the configuration is unchanged.
    public function testCredentialOptionsChooseTheRequestsOnlyCredential()
    {
        $others = [
            'Authorization' => 'Bearer caller',
            'Cookie' => 'caller=1',
            'Proxy-Authorization' => 'Basic caller',
            'X-Custom' => 'kept',
        ];
        $cases = [
            'the configured session' => ['session-a', [], ['x-filesapi-auth' => ['session-a']]],
            'the configured key' => [null, [], ['x-filesapi-key' => ['key-a']]],
            'an api_key option' => ['session-a', ['api_key' => 'key-b'], ['x-filesapi-key' => ['key-b']]],
            'a session_id option' => [null, ['session_id' => 'session-b'], ['x-filesapi-auth' => ['session-b']]],
            'both options' => [
                'session-a',
                ['session_id' => 'session-b', 'api_key' => 'key-b'],
                ['x-filesapi-auth' => ['session-b']],
            ],
            'an empty session_id and an api_key' => [
                'session-a',
                ['session_id' => '', 'api_key' => 'key-b'],
                ['x-filesapi-key' => ['key-b']],
            ],
            'an api_key over headers of both names' => [
                'session-a',
                ['api_key' => 'key-b', 'headers' => ['x-filesapi-key' => 'raw-key', 'X-FILESAPI-AUTH' => 'raw-session'] + $others],
                ['x-filesapi-key' => ['key-b']],
            ],
            'a session_id over headers of both names' => [
                null,
                ['session_id' => 'session-b', 'headers' => ['X-FilesAPI-Key' => 'raw-key', 'x-filesapi-auth' => 'raw-session'] + $others],
                ['x-filesapi-auth' => ['session-b']],
            ],
            'no credential option, with a header' => [
                'session-a',
                ['api_key' => '', 'headers' => ['X-FilesAPI-Key' => 'raw-key'] + $others],
                ['x-filesapi-auth' => ['session-a'], 'x-filesapi-key' => ['raw-key']],
            ],
        ];
        foreach ([null, '', false, 0, '0'] as $ignored) {
            $cases['options of ' . var_export($ignored, true)] = [
                'session-a',
                ['session_id' => $ignored, 'api_key' => $ignored],
                ['x-filesapi-auth' => ['session-a']],
            ];
        }
        $credentials = function ($request) {
            $sent = array_intersect_key(
                array_change_key_case($request->getHeaders()),
                ['x-filesapi-auth' => true, 'x-filesapi-key' => true]
            );
            ksort($sent);
            return $sent;
        };

        try {
            foreach ($cases as $case => list($session, $options, $expected)) {
                Files::setApiKey('key-a');
                Files::setSessionId($session);
                $history = [];
                $stack = HandlerStack::create(new MockHandler([
                    new Response(200, ['Content-Type' => 'application/json'], '[]'),
                ]));
                $stack->push(Middleware::history($history));
                Files::setHandler($stack);

                Folder::listFor('/', [], $options);

                $this->assertCount(1, $history, $case);
                $request = $history[0]['request'];
                $this->assertSame($expected, $credentials($request), $case);
                $given = isset($options['headers']) ? array_intersect_key($options['headers'], $others) : [];
                foreach ($given as $name => $value) {
                    $this->assertSame($value, $request->getHeaderLine($name), "$case: $name");
                }
                $this->assertSame(['key-a', $session], [Files::getApiKey(), Files::getSessionId()], $case);
            }

            // A model object's own options choose the credential of its requests in the same way.
            Files::setSessionId('session-a');
            $history = [];
            $stack = HandlerStack::create(new MockHandler([new Response(204), new Response(200), new Response(200)]));
            $stack->push(Middleware::history($history));
            Files::setHandler($stack);

            (new ApiKey(['id' => 5], ['api_key' => 'key-b']))->delete();
            $file = new File(['path' => 'a.txt'], ['api_key' => 'key-b']);
            $file->copyTo('b.txt');
            $file->moveTo('c.txt');

            $this->assertCount(3, $history);
            foreach ($history as $transaction) {
                $this->assertSame(['x-filesapi-key' => ['key-b']], $credentials($transaction['request']));
            }
        } finally {
            Files::setSessionId(null);
        }
    }

    // Creating a session sends no API key of the SDK's own, configured or given as an option, and given an api_key
    // option, no configured session or X-FilesAPI-Auth or X-FilesAPI-Key of the headers option either. Without a
    // credential option, the headers option is sent as it was, an X-FilesAPI-Key of the caller's own included.
    public function testCreatingASessionSendsNoApiKeyOfTheSdksOwn()
    {
        $cases = [
            'the configured key' => [null, [], []],
            'the configured session' => ['session-a', [], ['x-filesapi-auth' => ['session-a']]],
            'an api_key option over headers of both names' => [
                'session-a',
                ['api_key' => 'key-b', 'headers' => ['X-FilesAPI-Auth' => 'raw-session', 'x-filesapi-key' => 'raw-key']],
                [],
            ],
            'a session_id option' => [null, ['session_id' => 'session-b'], ['x-filesapi-auth' => ['session-b']]],
            'no credential option, with a key header' => [
                null,
                ['headers' => ['X-FilesAPI-Key' => 'raw-key']],
                ['x-filesapi-key' => ['raw-key']],
            ],
        ];

        try {
            foreach ($cases as $case => list($session, $options, $expected)) {
                Files::setApiKey('key-a');
                Files::setSessionId($session);
                $history = [];
                $stack = HandlerStack::create(new MockHandler([
                    new Response(201, ['Content-Type' => 'application/json'], '{"id": "session-new"}'),
                ]));
                $stack->push(Middleware::history($history));
                Files::setHandler($stack);

                Api::sendRequest('/sessions', 'POST', ['username' => 'motor', 'password' => 'vroom'], $options);

                $this->assertCount(1, $history, $case);
                $sent = array_intersect_key(
                    array_change_key_case($history[0]['request']->getHeaders()),
                    ['x-filesapi-auth' => true, 'x-filesapi-key' => true]
                );
                ksort($sent);
                $this->assertSame($expected, $sent, $case);
            }
        } finally {
            Files::setSessionId(null);
        }
    }

    // The SDK's own requests through sendRequest, to the API and to an external URL alike, carry its name and version
    // and then one comment naming this PHP and its operating system's family, within 190 bytes and 128 for the comment;
    // the external one carries no API credential. A User-Agent in the options' headers is still replaced by the SDK's,
    // and sendFile sends exactly the User-Agent it is given, with no API credential.
    public function testSdkRequestsNameThisPhpAndItsOperatingSystemInTheUserAgent()
    {
        Files::setBaseUrl('https://app.files.com');
        Files::setApiKey('test-key');
        Files::setSessionId(null);
        $history = [];
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], '[]'),
            new Response(200, ['Content-Type' => 'application/json'], '[]'),
            new Response(200, ['Content-Type' => 'application/json'], '[]'),
            new Response(200, ['ETag' => '"part"']),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        Files::setHandler($stack);

        Api::sendRequest('/folders', 'GET');
        Api::sendRequest('https://storage.example.test/object', 'GET');
        Api::sendRequest('/folders', 'GET', null, ['headers' => ['User-Agent' => 'Files.com PHP SDK v0.1 (files-sdk-meta/1; os=other; runtime=php)']]);
        Api::sendFile('https://storage.example.test/part-1?X-Amz-Signature=signed', 'PUT', 'hi', ['User-Agent' => 'Storage client']);

        $this->assertCount(4, $history);
        $identity = 'Files.com PHP SDK v' . Api::VERSION;
        $userAgent = $history[0]['request']->getHeaderLine('User-Agent');
        $families = ['Linux' => 'linux', 'Darwin' => 'macos', 'WINNT' => 'windows'];
        $os = isset($families[PHP_OS]) ? $families[PHP_OS] : '[a-z][a-z0-9-]{0,15}';
        // This PHP's own version follows runtime=php exactly when it is a token the comment can carry: a digit, then at
        // most 47 ASCII letters, digits, dots, plus signs, underscores and hyphens. Any other version, such as a
        // distribution build's with a tilde, is left out, never changed.
        $runtime = preg_match('/^[0-9][A-Za-z0-9.+_-]{0,47}$/D', PHP_VERSION) === 1 ? 'php\/' . preg_quote(PHP_VERSION, '/') : 'php';
        $pattern = '/^' . preg_quote($identity, '/') . ' \(files-sdk-meta\/1; os=' . $os . '; runtime=' . $runtime . '\)$/D';
        $this->assertSame(1, preg_match($pattern, $userAgent), $userAgent);
        $this->assertLessThanOrEqual(190, strlen($userAgent));
        $this->assertLessThanOrEqual(128, strlen($userAgent) - strlen($identity));
        $this->assertSame('test-key', $history[0]['request']->getHeaderLine('X-FilesAPI-Key'));

        $this->assertSame($userAgent, $history[1]['request']->getHeaderLine('User-Agent'));
        $this->assertFalse($history[1]['request']->hasHeader('X-FilesAPI-Key'));
        $this->assertSame($userAgent, $history[2]['request']->getHeaderLine('User-Agent'));
        $this->assertSame('Storage client', $history[3]['request']->getHeaderLine('User-Agent'));
        $this->assertFalse($history[3]['request']->hasHeader('X-FilesAPI-Key'));

        list($preparedPath, $preparedOptions) = Api::prepareApiRequest(Files::snapshot(), '/folders', 'GET');
        $this->assertSame($userAgent, $preparedOptions['headers']['User-Agent']);
    }

    // A runtime version the comment cannot carry is left out, an operating system outside the families it names is
    // other, and none is unknown. When the whole User-Agent would be longer than 190 bytes, the version goes first and
    // then the whole comment, and the SDK's identity is never shortened; one that is not printable ASCII gets no comment.
    public function testUserAgentMetadataStaysWithinItsBoundsWithoutChangingTheIdentity()
    {
        $identity = 'Files.com PHP SDK v1.2.3';
        // $identity, padded to $bytes.
        $padded = function ($bytes) use ($identity) {
            return $identity . str_repeat('0', $bytes - strlen($identity));
        };
        $cases = [
            'a release on Linux' => [$identity, '8.3.4', 'Linux', $identity . ' (files-sdk-meta/1; os=linux; runtime=php/8.3.4)'],
            'a distribution build on macOS' => [$identity, '8.1.2-1ubuntu2.14', 'Darwin', $identity . ' (files-sdk-meta/1; os=macos; runtime=php/8.1.2-1ubuntu2.14)'],
            'Windows' => [$identity, '8.2.0', 'WINNT', $identity . ' (files-sdk-meta/1; os=windows; runtime=php/8.2.0)'],
            'FreeBSD' => [$identity, '8.2.0', 'FreeBSD', $identity . ' (files-sdk-meta/1; os=freebsd; runtime=php/8.2.0)'],
            'another operating system' => [$identity, '8.2.0', 'SunOS', $identity . ' (files-sdk-meta/1; os=other; runtime=php/8.2.0)'],
            'no operating system' => [$identity, '8.2.0', '', $identity . ' (files-sdk-meta/1; os=unknown; runtime=php/8.2.0)'],
            'a version it cannot carry' => [$identity, '8.4.0 (dev)', 'Linux', $identity . ' (files-sdk-meta/1; os=linux; runtime=php)'],
            // 46 bytes, within the 48 a version may take: only the tilde keeps it out.
            'a distribution build whose version has a tilde' => [$identity, '5.6.40-1+ubuntu22.04.1+deb.sury.org+1~20260617', 'Linux', $identity . ' (files-sdk-meta/1; os=linux; runtime=php)'],
            'no version' => [$identity, '', 'Linux', $identity . ' (files-sdk-meta/1; os=linux; runtime=php)'],
            'room for the version' => [$padded(142), '8.3.4', 'Linux', $padded(142) . ' (files-sdk-meta/1; os=linux; runtime=php/8.3.4)'],
            'room without the version' => [$padded(143), '8.3.4', 'Linux', $padded(143) . ' (files-sdk-meta/1; os=linux; runtime=php)'],
            'no room for the comment' => [$padded(149), '8.3.4', 'Linux', $padded(149)],
            'an identity that is not printable ASCII' => [$identity . " Caf\xc3\xa9", '8.3.4', 'Linux', $identity . " Caf\xc3\xa9"],
        ];

        foreach ($cases as $case => list($name, $version, $os, $expected)) {
            $this->assertSame($expected, Api::userAgentWithMetadata($name, $version, $os), $case);
        }
    }

    public function testCrossOriginRedirectStripsFilesAuthHeaders()
    {
        Files::setBaseUrl('https://app.files.com');
        Files::setApiKey('test-key');
        Files::setSessionId('test-session');
        Files::setWorkspaceId(123);

        $history = [];
        $mock = new MockHandler([
            new Response(302, ['Location' => 'https://storage.example.test/download']),
            new Response(302, ['Location' => 'https://app.files.com/returned']),
            new Response(200, ['Content-Type' => 'application/json'], '[]')
        ]);
        $handler = function ($request, $options) use (&$history, $mock) {
            $history[] = ['request' => $request, 'options' => $options];
            return $mock($request, $options);
        };
        Files::setHandler($handler);

        Api::sendRequest('/folders', 'GET');

        $this->assertCount(3, $history);
        $redirectedRequest = $history[1]['request'];
        $this->assertFalse($redirectedRequest->hasHeader('X-FilesAPI-Key'));
        $this->assertFalse($redirectedRequest->hasHeader('X-FilesAPI-Auth'));
        $this->assertFalse($redirectedRequest->hasHeader('X-Files-Workspace-Id'));
        $returnedRequest = $history[2]['request'];
        $this->assertFalse($returnedRequest->hasHeader('X-FilesAPI-Key'));
        $this->assertFalse($returnedRequest->hasHeader('X-FilesAPI-Auth'));
        $this->assertFalse($returnedRequest->hasHeader('X-Files-Workspace-Id'));

        Files::setSessionId(null);
        Files::setWorkspaceId(null);
    }

    // A 307 would send the request again, its body and the password in it included, to whatever origin it names.
    public function testRedirectToAnotherOriginDoesNotSendTheRequestBody()
    {
        Files::setBaseUrl('https://app.files.com');
        Files::setApiKey('test-key');

        $history = [];
        $mock = new MockHandler([
            new Response(307, ['Location' => 'https://storage.example.test/sessions']),
            new Response(200, ['Content-Type' => 'application/json'], '{}')
        ]);
        $handler = function ($request, $options) use (&$history, $mock) {
            $history[] = ['request' => $request, 'options' => $options];
            return $mock($request, $options);
        };
        Files::setHandler($handler);

        try {
            Api::sendRequest('/sessions', 'POST', ['username' => 'bob', 'password' => 'secret']);
            $this->fail('The redirect was followed.');
        } catch (ApiBadResponseException $error) {
            $this->assertSame(307, $error->getCode());
        }

        $this->assertCount(1, $history, 'The request was sent once, to the API origin only.');
        $this->assertSame('app.files.com', $history[0]['request']->getUri()->getHost());
    }

    public function testSameOriginRedirectKeepsFilesAuthHeaders()
    {
        Files::setBaseUrl('https://app.files.com');
        Files::setApiKey('test-key');
        Files::setSessionId(null);
        Files::setWorkspaceId(123);

        $history = [];
        $mock = new MockHandler([
            new Response(302, ['Location' => 'https://app.files.com/redirected']),
            new Response(200, ['Content-Type' => 'application/json'], '[]')
        ]);
        $handler = function ($request, $options) use (&$history, $mock) {
            $history[] = ['request' => $request, 'options' => $options];
            return $mock($request, $options);
        };
        Files::setHandler($handler);

        Api::sendRequest('/folders', 'GET');

        $this->assertCount(2, $history);
        $redirectedRequest = $history[1]['request'];
        $this->assertEquals('test-key', $redirectedRequest->getHeaderLine('X-FilesAPI-Key'));
        $this->assertEquals('123', $redirectedRequest->getHeaderLine('X-Files-Workspace-Id'));

        Files::setWorkspaceId(null);
    }

    public function testFileDeleteEncodesReturnedPathBeforeRequest()
    {
        Files::setApiKey('test-key');

        $history = [];
        $mock = new MockHandler([
            new Response(204, [], '')
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        Files::setHandler($stack);

        \Files\Model\File::deletePath('root/data?recursive=true');

        $this->assertCount(1, $history);
        $uri = $history[0]['request']->getUri();
        $this->assertEquals('/api/rest/v1/files/root%2Fdata%3Frecursive%3Dtrue', $uri->getPath());
        $this->assertEquals('', $uri->getQuery());
    }

    // In a workspace, the API can report an upload part's path as the site path of the workspace's file.
    public function testUploadEndsAtItsDestinationNotThePathItsPartsReport()
    {
        Files::setBaseUrl('https://app.files.com');
        Files::setApiKey('test-key');
        Files::setWorkspaceId(123);
        $destination = 'reports/daily.csv';
        $data = 'hello';
        $sourceFilePath = tempnam(sys_get_temp_dir(), 'files-upload');
        file_put_contents($sourceFilePath, $data);
        $uploads = [
            'uploadFile' => function () use ($destination, $sourceFilePath) {
                \Files\Model\File::uploadFile($destination, $sourceFilePath);
            },
            // A file handle: PHP 5.6 reports a php://temp stream's end only after reading past it, which adds a part.
            'uploadData' => function () use ($destination, $sourceFilePath) {
                $stream = fopen($sourceFilePath, 'rb');
                try {
                    \Files\Model\File::uploadData($destination, $stream);
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }
            },
        ];

        try {
            foreach ($uploads as $upload => $uploadToDestination) {
                $history = [];
                // Header names are case-insensitive: storage, and any response over HTTP/2, can send etag in lowercase.
                $mock = new MockHandler([
                    $this->uploadPartResponse(1),
                    new Response(200, ['ETag' => '"etag-1"']),
                    $this->uploadPartResponse(2),
                    new Response(200, ['etag' => '"etag-2"']),
                    new Response(201, ['Content-Type' => 'application/json'], '{"path": "reports/daily.csv"}'),
                ]);
                $stack = HandlerStack::create($mock);
                $stack->push(Middleware::history($history));
                Files::setHandler($stack);

                $uploadToDestination();

                $requestLines = array_map(function ($transaction) {
                    return $transaction['request']->getMethod() . ' ' . $transaction['request']->getUri();
                }, $history);
                $this->assertSame([
                    'POST https://app.files.com/api/rest/v1/file_actions/begin_upload/reports%2Fdaily.csv',
                    'PUT https://storage.example.test/part-1?X-Amz-Signature=signed',
                    'POST https://app.files.com/api/rest/v1/file_actions/begin_upload/reports%2Fdaily.csv',
                    'PUT https://storage.example.test/part-2?X-Amz-Signature=signed',
                    'POST https://app.files.com/api/rest/v1/files/reports%2Fdaily.csv',
                ], $requestLines, $upload);

                foreach ([0, 2, 4] as $apiRequest) {
                    $workspaceId = $history[$apiRequest]['request']->getHeaderLine('X-Files-Workspace-Id');
                    $this->assertSame('123', $workspaceId, $upload);
                }
                $this->assertSame('hel', (string) $history[1]['request']->getBody(), $upload);
                $this->assertSame('lo', (string) $history[3]['request']->getBody(), $upload);

                $completion = json_decode((string) $history[4]['request']->getBody(), true);
                $this->assertSame('end', $completion['action'], $upload);
                // Every helper asks Files.com to finish the upload in the background where it can; its own storage
                // answers with the File at once, which completes the upload.
                $this->assertTrue($completion['async_finalize'], $upload);
                $this->assertSame('upload-ref', $completion['ref'], $upload);
                $this->assertSame([
                    ['etag' => '"etag-1"', 'part' => 1],
                    ['etag' => '"etag-2"', 'part' => 2],
                ], $completion['etags'], $upload);
                $this->assertSame(strlen($data), $completion['size'], $upload);
            }
        } finally {
            Files::setWorkspaceId(null);
            unlink($sourceFilePath);
        }
    }

    // What a download reports comes from its own response's headers: Content-Length for the bytes received, and
    // Content-Range's total for a range, or else the bytes received. Header names are case-insensitive; the generated
    // simulator sends these in lowercase (content-length, content-range, etag), as any response over HTTP/2 does.
    public function testDownloadReportsItsLengthFromHeadersInAnyCase()
    {
        Files::setApiKey('test-key');
        $metadata = json_encode([
            'path' => 'reports/daily.csv',
            'download_uri' => 'https://storage.example.test/download?X-Amz-Signature=signed',
        ]);
        $lowercase = ['content-type' => 'application/octet-stream', 'content-length' => '5', 'accept-ranges' => 'bytes', 'etag' => '"e"'];
        $downloads = [
            'whole, lowercase' => [new Response(200, $lowercase, 'hello'), null, 'hello', 5, 5],
            'whole, capitalized' => [new Response(200, ['Content-Length' => '5'], 'hello'), null, 'hello', 5, 5],
            'range, lowercase' => [new Response(206, array_merge($lowercase, ['content-length' => '3', 'content-range' => 'bytes 1-3/5']), 'ell'), [1, 3], 'ell', 3, 5],
        ];

        foreach ($downloads as $download => list($response, $range, $bytes, $received, $total)) {
            $mock = new MockHandler([new Response(200, ['Content-Type' => 'application/json'], $metadata), $response]);
            Files::setHandler($mock);
            $destination = tempnam(sys_get_temp_dir(), 'files-download');

            try {
                $result = $range
                    ? File::partialDownloadToFile('reports/daily.csv', $destination, $range[0], $range[1])
                    : File::downloadToFile('reports/daily.csv', $destination);

                $this->assertCount(0, $mock, $download);
                $this->assertSame($bytes, file_get_contents($destination), $download);
                $this->assertSame($received, $result->received, $download);
                $this->assertSame($total, $result->total, $download);
            } finally {
                unlink($destination);
            }
        }
    }

    // Each part goes as its grant says: with the http_method granted (PUT when it gives none) and exactly the headers
    // granted, under the names granted. Content-Type application/octet-stream and the part's Content-Length are added
    // only when the grant names no such header, in any case; a granted Content-Length other than the part's own is
    // refused before the part is sent.
    public function testUploadSendsEachPartAsItsGrantSays()
    {
        $sourceFilePath = $this->uploadSource('hi');
        $octetStream = ['Content-Length' => ['2'], 'Content-Type' => ['application/octet-stream']];
        $grants = [
            'a method and headers' => [
                ['http_method' => 'POST', 'headers' => ['content-type' => 'text/plain; charset=binary', 'x-amz-meta-probe' => 'kept']],
                'POST',
                ['Content-Length' => ['2'], 'content-type' => ['text/plain; charset=binary'], 'x-amz-meta-probe' => ['kept']],
            ],
            'no headers' => [[], 'PUT', $octetStream],
            'no http_method' => [['http_method' => null], 'PUT', $octetStream],
            'its own Content-Length' => [['headers' => ['content-length' => '2']], 'PUT', ['Content-Type' => ['application/octet-stream'], 'content-length' => ['2']]],
        ];

        try {
            foreach ($grants as $case => list($grant, $method, $headers)) {
                list($requests, $error) = $this->uploadAgainst(['grant' => $grant], function () use ($sourceFilePath) {
                    File::uploadFile('reports/daily.csv', $sourceFilePath);
                });

                $this->assertNull($error, $case);
                $parts = self::requestsOf($requests, 'storage');
                $this->assertCount(1, $parts, $case);
                $this->assertSame([$method, 'hi'], [$parts[0]['method'], $parts[0]['body']], $case);
                $sent = array_diff_key($parts[0]['headers'], ['Host' => true, 'User-Agent' => true]);
                ksort($sent);
                $this->assertSame($headers, $sent, $case);
            }

            list($requests, $error) = $this->uploadAgainst(['grant' => ['headers' => ['Content-Length' => '3']]], function () use ($sourceFilePath) {
                File::uploadFile('reports/daily.csv', $sourceFilePath);
            });
            $this->assertInstanceOf(ApiBadResponseException::class, $error);
            $this->assertSame([[], []], [self::requestsOf($requests, 'storage'), self::requestsOf($requests, 'end')]);
        } finally {
            unlink($sourceFilePath);
        }
    }

    // A part is acknowledged only by a success with exactly one ETag that is not empty. Without one the upload stops
    // there: progress is not told, and no later part is planned and no end sent.
    public function testUploadStopsAtAPartNotAcknowledgedByOneETag()
    {
        $answers = [
            'no ETag' => new Response(200),
            'an empty ETag' => new Response(200, ['ETag' => '']),
            'two ETags' => new Response(200, ['ETag' => ['"a"', '"b"']]),
        ];

        foreach ($answers as $case => $answer) {
            $progress = [];
            $service = ['storage' => function () use ($answer) {
                return $answer;
            }];
            list($requests, $error) = $this->uploadAgainst($service, function () use (&$progress) {
                File::uploadData('reports/daily.csv', 'hello', [], ['progress' => function ($event) use (&$progress) {
                    $progress[] = $event;
                }]);
            });

            $this->assertInstanceOf(ApiBadResponseException::class, $error, $case);
            $this->assertSame([], $progress, $case);
            $this->assertCount(1, self::requestsOf($requests, 'begin'), $case);
            $this->assertCount(1, self::requestsOf($requests, 'storage'), $case);
            $this->assertSame([], self::requestsOf($requests, 'end'), $case);
        }
    }

    // A grant asking for form parameters or a form body, which the helpers do not send, is refused before any part is
    // sent; an empty one asks for nothing.
    public function testUploadRefusesAGrantAskingForParametersOrABody()
    {
        $grants = [
            'parameters' => [['parameters' => ['policy' => 'p']], NotImplementedException::class],
            'send' => [['send' => ['file' => 'file']], NotImplementedException::class],
            'empty parameters and send' => [['parameters' => new \stdClass(), 'send' => []], null],
        ];

        foreach ($grants as $case => list($grant, $class)) {
            list($requests, $error) = $this->uploadAgainst(['grant' => $grant], function () {
                File::uploadData('reports/daily.csv', 'hi');
            });

            $sent = [count(self::requestsOf($requests, 'storage')), count(self::requestsOf($requests, 'end'))];
            if ($class === null) {
                $this->assertNull($error, $case);
                $this->assertSame([1, 1], $sent, $case);
            } else {
                $this->assertInstanceOf($class, $error, $case);
                $this->assertSame([0, 0], $sent, $case);
            }
        }
    }

    // What begin_upload grants must be exactly the part asked for, of the upload's ref, with a positive partsize and an
    // upload_uri; anything else is refused before that part is sent. The helpers before begin_upload read no list of
    // parts, so this has no counterpart in them.
    public function testUploadRefusesAGrantThatIsNotThePartAskedFor()
    {
        $answers = [
            'two parts' => function ($number, $part) {
                return [$part, array_merge($part, ['part_number' => $number + 1])];
            },
            'no part' => function () {
                return [];
            },
            'another part' => function ($number, $part) {
                return [array_merge($part, ['part_number' => $number + 1])];
            },
            'another ref for part 2' => function ($number, $part) {
                return [array_merge($part, ['ref' => $number === 1 ? 'upload-ref' : 'other-ref'])];
            },
            'partsize 0' => function ($number, $part) {
                return [array_merge($part, ['partsize' => 0])];
            },
            'no upload_uri' => function ($number, $part) {
                return [array_merge($part, ['upload_uri' => ''])];
            },
        ];

        foreach ($answers as $case => $parts) {
            list($requests, $error) = $this->uploadAgainst(['parts' => $parts], function () {
                File::uploadData('reports/daily.csv', 'hello');
            });

            $this->assertInstanceOf(ApiBadResponseException::class, $error, $case);
            $sent = [count(self::requestsOf($requests, 'storage')), count(self::requestsOf($requests, 'end'))];
            $this->assertSame([$case === 'another ref for part 2' ? 1 : 0, 0], $sent, $case);
        }
    }

    // A part whose grant says it cannot be retried (retry_parts false) is sent once: a connection failure stops the
    // upload, with no progress, later part or end. Otherwise (true, null or none, the SDK's own policy) a part is
    // retried as any request is, as the upload's API requests (its first begin_upload and its end here) still are.
    public function testUploadRetriesAPartOnlyWhenItsGrantAllows()
    {
        $originalMinDelay = Files::$minNetworkRetryDelay;
        $originalMaxDelay = Files::$maxNetworkRetryDelay;
        Files::$minNetworkRetryDelay = 0;
        Files::$maxNetworkRetryDelay = 0;
        $grants = [
            'retry_parts false' => [['retry_parts' => false], false],
            'retry_parts true' => [['retry_parts' => true], true],
            'retry_parts null' => [['retry_parts' => null], true],
            'no retry_parts' => [[], true],
        ];

        try {
            foreach ($grants as $case => list($grant, $retried)) {
                // Storage that cannot be reached at the first attempt, or at any.
                $failures = [
                    'once' => function ($request, $attempt) {
                        return $attempt === 1 ? new ConnectException('cURL error 7: Failed to connect', $request) : new Response(200, ['ETag' => '"e"']);
                    },
                    'always' => function ($request) {
                        return new ConnectException('cURL error 7: Failed to connect', $request);
                    },
                ];
                foreach ($failures as $failure => $storage) {
                    $what = $case . ', storage failing ' . $failure;
                    $progress = [];
                    $service = ['grant' => $grant, 'storage' => $storage, 'fail_first' => ['begin', 'end']];
                    list($requests, $error) = $this->uploadAgainst($service, function () use (&$progress) {
                        File::uploadData('reports/daily.csv', 'hi', [], ['progress' => function ($event) use (&$progress) {
                            $progress[] = $event;
                        }]);
                    });

                    $sent = [count(self::requestsOf($requests, 'begin')), count(self::requestsOf($requests, 'storage')), count(self::requestsOf($requests, 'end'))];
                    if (!$retried) {
                        $this->assertInstanceOf(ApiConnectException::class, $error, $what);
                        $this->assertSame([2, 1, 0], $sent, $what);
                        $this->assertSame([], $progress, $what);
                    } elseif ($failure === 'once') {
                        $this->assertNull($error, $what);
                        $this->assertSame([2, 2, 2], $sent, $what);
                    } else {
                        $this->assertInstanceOf(ApiConnectException::class, $error, $what);
                        $this->assertSame([2, 1 + Files::$maxNetworkRetries, 0], $sent, $what);
                    }
                }
            }
        } finally {
            Files::$minNetworkRetryDelay = $originalMinDelay;
            Files::$maxNetworkRetryDelay = $originalMaxDelay;
        }
    }

    // Storage's word that a part's URL expired renews it: begin_upload for the same part of the same upload, by its ref
    // (the first part's too), and the same bytes sent again, unless the part's grant or its renewed one says retry_parts
    // false, or the renewed one changes the part. The part's renewals, at most three, and its connection retries share
    // Files::$maxNetworkRetries; another refusal is not renewed. Rows: Files::$maxNetworkRetries, storage's answers to
    // the part before it acknowledges it, the first and the renewed grant, and the part's sends and grants.
    public function testUploadRenewsAPartWhoseUrlStorageSaysExpired()
    {
        $expired = new Response(403, ['Content-Type' => 'application/xml'], '<Error><Code>AccessDenied</Code><Message>Request has expired</Message></Error>');
        $expiredJson = new Response(403, ['Content-Type' => 'application/json'], '{"type":"upload_request_expired"}');
        $denied = new Response(403, ['Content-Type' => 'application/xml'], '<Error><Code>AccessDenied</Code><Message>Access Denied</Message></Error>');
        $unreachable = 'unreachable';
        $rows = [
            'renewed' => [3, [$expired], [], [], 2, 2, null],
            'renewed for Files.com JSON' => [3, [$expiredJson], [], [], 2, 2, null],
            'renewed at most three times' => [3, [$expired, $expired, $expired, $expired], [], [], 4, 4, ApiBadResponseException::class],
            'renewed as one of the retries a connection failure also takes' => [1, [$expired, $unreachable], [], [], 2, 2, ApiConnectException::class],
            'not renewed without a retry left' => [0, [$expired], [], [], 1, 1, ApiBadResponseException::class],
            'not renewed for a grant saying retry_parts false' => [3, [$expired], ['retry_parts' => false], [], 1, 1, ApiBadResponseException::class],
            'not sent under a renewed grant saying retry_parts false' => [3, [$expired], [], ['retry_parts' => false], 1, 2, ApiBadResponseException::class],
            'not sent under a renewed grant for another size' => [3, [$expired], [], ['partsize' => 4], 1, 2, ApiBadResponseException::class],
            'not renewed for another denial' => [3, [$denied], [], [], 1, 1, ApiBadResponseException::class],
        ];
        $saved = [Files::$maxNetworkRetries, Files::$minNetworkRetryDelay, Files::$maxNetworkRetryDelay];
        Files::$minNetworkRetryDelay = 0;
        Files::$maxNetworkRetryDelay = 0;
        try {
            foreach ($rows as $case => list($retries, $answers, $first, $renewed, $sends, $grants, $expectedError)) {
                Files::$maxNetworkRetries = $retries;
                $granted = 0;
                $service = [
                    'grant' => $first,
                    'parts' => function ($number, $part) use (&$granted, $renewed) {
                        return [++$granted > 1 ? array_merge($part, $renewed) : $part];
                    },
                    'storage' => function ($request, $attempt) use ($answers, $unreachable) {
                        if (!isset($answers[$attempt - 1])) {
                            return new Response(200, ['ETag' => '"etag-' . $attempt . '"']);
                        }

                        return $answers[$attempt - 1] === $unreachable ? new ConnectException('cURL error 7: Failed to connect', $request) : $answers[$attempt - 1];
                    },
                ];
                list($requests, $error) = $this->uploadAgainst($service, function () {
                    File::uploadData('reports/daily.csv', 'hi');
                });

                $this->assertSame($expectedError, $error ? get_class($error) : null, $case);
                $begins = self::requestsOf($requests, 'begin');
                $this->assertSame(array_fill(0, $sends, 'hi'), array_column(self::requestsOf($requests, 'storage'), 'body'), $case);
                $this->assertCount($grants, $begins, $case);
                foreach (array_slice($begins, 1) as $renewal) {
                    $this->assertSame(['upload-ref', 1, 1], [$renewal['json']['ref'], $renewal['json']['part'], $renewal['json']['parts']], $case);
                }
                $this->assertCount($expectedError ? 0 : 1, self::requestsOf($requests, 'end'), $case);
            }
        } finally {
            list(Files::$maxNetworkRetries, Files::$minNetworkRetryDelay, Files::$maxNetworkRetryDelay) = $saved;
        }
    }

    // provided_mtime and custom_metadata, which only the end of an upload takes, go to its end as given (by key, so a
    // null provided_mtime goes as null) and to no begin_upload; the other parameters go with the first part's request.
    public function testUploadSendsTheParametersOfItsEndToItsEnd()
    {
        $sourceFilePath = $this->uploadSource('hello');
        $params = [
            'provided_mtime' => '2001-02-03T04:05:06Z',
            'custom_metadata' => ['team' => 'reports'],
            'mkdir_parents' => true,
            'copy_behaviors' => true,
            'x_unknown' => 'kept',
        ];
        $uploads = [
            'uploadFile' => [function () use ($sourceFilePath, $params) {
                File::uploadFile('reports/daily.csv', $sourceFilePath, $params);
            }, ['provided_mtime' => '2001-02-03T04:05:06Z', 'custom_metadata' => ['team' => 'reports']], ['mkdir_parents' => true, 'copy_behaviors' => true, 'x_unknown' => 'kept']],
            'uploadData, a null provided_mtime' => [function () {
                File::uploadData('reports/daily.csv', 'hello', ['provided_mtime' => null]);
            }, ['provided_mtime' => null], []],
        ];

        try {
            foreach ($uploads as $upload => list($uploadToDestination, $end, $forwarded)) {
                list($requests, $error) = $this->uploadAgainst([], $uploadToDestination);

                $this->assertNull($error, $upload);
                $begins = self::requestsOf($requests, 'begin');
                $this->assertCount(2, $begins, $upload);
                $this->assertSame($forwarded, array_intersect_key($begins[0]['json'], $params), $upload);
                foreach ($begins as $begin) {
                    $this->assertSame([], array_intersect_key($begin['json'], ['provided_mtime' => true, 'custom_metadata' => true]), $upload);
                }
                $ends = self::requestsOf($requests, 'end');
                $this->assertCount(1, $ends, $upload);
                $this->assertSame($end, array_intersect_key($ends[0]['json'], $end), $upload);
                $this->assertSame([], array_intersect_key($ends[0]['json'], ['mkdir_parents' => true, 'copy_behaviors' => true, 'x_unknown' => true]), $upload);
            }
        } finally {
            unlink($sourceFilePath);
        }
    }

    // The helpers own where an upload goes, its parts and ref, and its end's action, size, length, ETags and restart: a
    // caller's parameter of one of those names (part 1 included) is accepted and not sent, so it changes none of them.
    public function testUploadKeepsItsDestinationAndPartsWhateverItsParametersSay()
    {
        $params = [
            'part' => 1,
            'parts' => 9,
            'path' => 'elsewhere/x.csv',
            'ref' => 'caller-ref',
            'restart' => 2,
            'action' => 'append',
            'size' => 99,
            'length' => 99,
            'etags' => [['etag' => 'x', 'part' => 1]],
            'mkdir_parents' => true,
        ];
        list($requests, $error) = $this->uploadAgainst([], function () use ($params) {
            File::uploadData('reports/daily.csv', 'hello', $params);
        });

        $this->assertNull($error);
        foreach ($requests as $request) {
            if ($request['kind'] !== 'storage') {
                $this->assertStringEndsWith('/reports%2Fdaily.csv', $request['path']);
            }
        }
        $begins = self::requestsOf($requests, 'begin');
        $this->assertCount(2, $begins);
        $first = $begins[0]['json'];
        $this->assertSame([1, true], [$first['part'], $first['mkdir_parents']]);
        foreach (['parts' => 9, 'path' => 'elsewhere/x.csv', 'ref' => 'caller-ref', 'restart' => 2, 'action' => 'append', 'size' => 99, 'length' => 99] as $name => $value) {
            $this->assertFalse(isset($first[$name]) && $first[$name] === $value, 'The first begin_upload sent the caller\'s ' . $name);
        }
        $this->assertArrayNotHasKey('etags', $first);
        $this->assertSame(['upload-ref', 2], [$begins[1]['json']['ref'], $begins[1]['json']['part']]);

        $ends = self::requestsOf($requests, 'end');
        $this->assertCount(1, $ends);
        $end = $ends[0]['json'];
        $this->assertSame(['end', 'upload-ref', 5], [$end['action'], $end['ref'], $end['size']]);
        $this->assertSame([['etag' => '"etag-1"', 'part' => 1], ['etag' => '"etag-2"', 'part' => 2]], $end['etags']);
        $this->assertSame([], array_intersect_key($end, ['parts' => true, 'restart' => true, 'length' => true, 'part' => true]));
    }

    // Each part is filled from as many reads as it takes: a source giving at most 3 bytes a read (a socket) still sends
    // parts of the granted partsize.
    public function testUploadFillsEachPartFromShortReads()
    {
        list($source, $writer) = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        fwrite($writer, 'abcdefghij');
        fclose($writer);
        stream_set_chunk_size($source, 3);

        list($requests, $error) = $this->uploadAgainst(['partsize' => 4], function () use ($source) {
            File::uploadData('reports/daily.csv', $source);
        });

        $this->assertNull($error);
        $this->assertSame(['abcd', 'efgh', 'ij'], array_column(self::requestsOf($requests, 'storage'), 'body'));
        $this->assertSame(10, self::requestsOf($requests, 'end')[0]['json']['size']);
    }

    // A source whose read fails (a handle open for writing only), or that gives nothing before its end (a non-blocking
    // socket with nothing to read yet), stops the upload before that part is sent or the upload ends; the caller's
    // stream stays open.
    public function testUploadStopsWhenItsSourceFailsOrGivesNothing()
    {
        $writeOnlyPath = tempnam(sys_get_temp_dir(), 'files-upload');
        list($socket, $peer) = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        stream_set_blocking($socket, false);
        $sources = ['a failing read' => fopen($writeOnlyPath, 'wb'), 'an empty read before the end' => $socket];
        // PHP 7.4 and later report a failed read as a notice, and return false.
        $originalReporting = error_reporting(E_ALL & ~E_NOTICE);

        try {
            foreach ($sources as $case => $source) {
                list($requests, $error) = $this->uploadAgainst([], function () use ($source) {
                    File::uploadData('reports/daily.csv', $source);
                });

                $this->assertInstanceOf(InvalidParameterException::class, $error, $case);
                $this->assertSame([0, 0], [count(self::requestsOf($requests, 'storage')), count(self::requestsOf($requests, 'end'))], $case);
                $this->assertTrue(is_resource($source), $case);
            }
        } finally {
            error_reporting($originalReporting);
            foreach ([$sources['a failing read'], $socket, $peer] as $stream) {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
            unlink($writeOnlyPath);
        }
    }

    // Kept: an empty source is one empty part, a file ending exactly where a part ends sends one more, empty, part,
    // and empty data is refused.
    public function testUploadOfAnEmptySourceOrOneEndingWhereAPartEnds()
    {
        $empty = fopen('php://temp', 'r+');
        $sourceFilePath = $this->uploadSource('abcdef');
        $uploads = [
            'an empty stream' => [function () use ($empty) {
                File::uploadData('reports/daily.csv', $empty);
            }, [''], 0],
            'a file of two whole parts' => [function () use ($sourceFilePath) {
                File::uploadFile('reports/daily.csv', $sourceFilePath);
            }, ['abc', 'def', ''], 6],
        ];

        try {
            foreach ($uploads as $upload => list($uploadToDestination, $parts, $size)) {
                list($requests, $error) = $this->uploadAgainst([], $uploadToDestination);

                $this->assertNull($error, $upload);
                $this->assertSame($parts, array_column(self::requestsOf($requests, 'storage'), 'body'), $upload);
                $this->assertSame($size, self::requestsOf($requests, 'end')[0]['json']['size'], $upload);
            }

            list($requests, $error) = $this->uploadAgainst([], function () {
                File::uploadData('reports/daily.csv', '');
            });
            $this->assertInstanceOf(MissingParameterException::class, $error);
            $this->assertSame([], $requests);
        } finally {
            unlink($sourceFilePath);
        }
    }

    // A caller's stream stays open when the upload fails before its end, a progress callback throwing after the last
    // part included, and is closed once every part is acknowledged and progress has returned, before the end: so a
    // failing end leaves it closed.
    public function testUploadDataClosesTheCallersStreamOnlyOnceEveryPartIsAcknowledged()
    {
        $thrown = new \RuntimeException('progress failed');
        $cases = [
            'a part failing' => [['storage' => function () {
                return new Response(500);
            }], null, ApiServerException::class, true],
            'progress throwing after the last part' => [[], function ($event) use ($thrown) {
                if ($event['part_number'] === 2) {
                    throw $thrown;
                }
            }, \RuntimeException::class, true],
            'the end failing' => [['end' => function () {
                return new Response(500);
            }], null, ApiServerException::class, false],
            'success' => [[], null, null, false],
        ];

        foreach ($cases as $case => list($service, $progress, $class, $open)) {
            $stream = fopen('php://temp', 'r+');
            fwrite($stream, 'hello');
            rewind($stream);
            list($requests, $error) = $this->uploadAgainst($service, function () use ($stream, $progress) {
                File::uploadData('reports/daily.csv', $stream, [], $progress ? ['progress' => $progress] : []);
            });

            if ($class === null) {
                $this->assertNull($error, $case);
            } else {
                $this->assertInstanceOf($class, $error, $case);
            }
            $this->assertSame($open, is_resource($stream), $case);
            if ($progress) {
                $this->assertSame($thrown, $error, $case);
                $this->assertSame([2, 0], [count(self::requestsOf($requests, 'storage')), count(self::requestsOf($requests, 'end'))], $case);
            }
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    // uploadFile's own handle on the file is closed when the upload fails, as when it succeeds.
    public function testUploadFileClosesItsOwnHandleOnEveryPath()
    {
        if (!function_exists('get_resources')) {
            $this->markTestSkipped('Counting open handles needs get_resources (PHP 7)');
        }

        $sourceFilePath = $this->uploadSource('hello');
        $handles = function () use ($sourceFilePath) {
            return count(array_filter(get_resources('stream'), function ($stream) use ($sourceFilePath) {
                $meta = stream_get_meta_data($stream);
                return isset($meta['uri']) && $meta['uri'] === $sourceFilePath;
            }));
        };
        $failing = ['storage' => function () {
            return new Response(500);
        }];

        try {
            foreach (['a part failing' => [$failing, ApiServerException::class], 'success' => [[], null]] as $case => list($service, $class)) {
                list(, $error) = $this->uploadAgainst($service, function () use ($sourceFilePath) {
                    File::uploadFile('reports/daily.csv', $sourceFilePath);
                });

                $this->assertSame($class, $error === null ? null : get_class($error), $case);
                $this->assertSame(0, $handles(), $case);
            }
        } finally {
            unlink($sourceFilePath);
        }
    }

    // progress, an option of the helpers alone, is called after each part is acknowledged with total_bytes (null for a
    // caller's stream), acknowledged_bytes, part_number and part_bytes, and reaches no request. The other options go to
    // the upload's API requests only, so a part's storage request carries no API credential or workspace.
    public function testUploadReportsProgressAfterEachAcknowledgedPart()
    {
        $sourceFilePath = $this->uploadSource('hello');
        $events = function ($total) {
            return [
                ['total_bytes' => $total, 'acknowledged_bytes' => 3, 'part_number' => 1, 'part_bytes' => 3],
                ['total_bytes' => $total, 'acknowledged_bytes' => 5, 'part_number' => 2, 'part_bytes' => 2],
            ];
        };
        $uploads = [
            'uploadFile' => [function ($options) use ($sourceFilePath) {
                File::uploadFile('reports/daily.csv', $sourceFilePath, [], $options);
            }, 5, '/reports%2Fdaily.csv'],
            'uploadData, a string' => [function ($options) {
                File::uploadData('reports/daily.csv', 'hello', [], $options);
            }, 5, '/reports%2Fdaily.csv'],
            'uploadData, a stream' => [function ($options) use ($sourceFilePath) {
                File::uploadData('reports/daily.csv', fopen($sourceFilePath, 'rb'), [], $options);
            }, null, '/reports%2Fdaily.csv'],
            'uploadToRemoteServer' => [function ($options) use ($sourceFilePath) {
                File::uploadToRemoteServer(5, 'daily.csv', $sourceFilePath, [], $options);
            }, 5, '/_%2FRemoteServers%2F5%2Fdaily.csv'],
        ];

        try {
            foreach ($uploads as $upload => list($uploadWith, $total, $destination)) {
                $progress = [];
                $options = ['workspace_id' => 77, 'api_key' => 'option-key', 'progress' => function ($event) use (&$progress) {
                    $progress[] = $event;
                }];
                list($requests, $error) = $this->uploadAgainst([], function () use ($uploadWith, $options) {
                    $uploadWith($options);
                });

                $this->assertNull($error, $upload);
                $this->assertSame($events($total), $progress, $upload);
                foreach ($requests as $request) {
                    $this->assertNotContains('progress', $request['options'], $upload);
                    $credentials = array_intersect_key(array_change_key_case($request['headers']), ['x-filesapi-key' => true, 'x-filesapi-auth' => true, 'x-files-workspace-id' => true]);
                    if ($request['kind'] === 'storage') {
                        $this->assertSame([], $credentials, $upload);
                    } else {
                        $this->assertStringEndsWith($destination, $request['path'], $upload);
                        $this->assertSame(['x-filesapi-key' => ['option-key'], 'x-files-workspace-id' => ['77']], $credentials, $upload);
                    }
                }
            }

            list($requests, $error) = $this->uploadAgainst([], function () use ($sourceFilePath) {
                File::uploadFile('reports/daily.csv', $sourceFilePath, [], ['progress' => 'not a callable']);
            });
            $this->assertInstanceOf(InvalidParameterException::class, $error);
            $this->assertSame([], $requests);
        } finally {
            unlink($sourceFilePath);
        }
    }

    // A progress callback that throws cancels the upload where it is: what it throws comes out of the helper as it
    // was, after the one part acknowledged, with no later part and no end.
    public function testUploadCancelledByItsProgressCallbackStopsThere()
    {
        $sourceFilePath = $this->uploadSource('hello');
        $cancelled = new \RuntimeException('cancelled');
        $calls = 0;

        try {
            list($requests, $error) = $this->uploadAgainst([], function () use ($sourceFilePath, $cancelled, &$calls) {
                File::uploadFile('reports/daily.csv', $sourceFilePath, [], ['progress' => function () use ($cancelled, &$calls) {
                    $calls++;
                    throw $cancelled;
                }]);
            });

            $this->assertSame($cancelled, $error);
            $this->assertSame(1, $calls);
            $sent = [count(self::requestsOf($requests, 'begin')), count(self::requestsOf($requests, 'storage')), count(self::requestsOf($requests, 'end'))];
            $this->assertSame([1, 1, 0], $sent);
        } finally {
            unlink($sourceFilePath);
        }
    }

    // Files.com can finish an upload to a remote server mount or an Agent in the background: it answers the end 202
    // pending, with or without a percentage, and the helper sends the same end again one, two, then three seconds after
    // each answer until the File comes back, and only then returns; another upload's waits start again from one second. Each pending answer is reported as the last part's report, its byte
    // counts unchanged and part_bytes 0, with finalizing and finalization_progress; pending at 100 is still pending.
    // Every repeat is the first end as it was sent: its body, credential, site, handler and timeouts, though the
    // progress callback changed the SDK's settings meanwhile.
    public function testUploadWaitsWhileFilesComFinishesItInTheBackground()
    {
        $sourceFilePath = $this->uploadSource('hello');
        $readTimeout = Files::$readTimeout;
        $reports = [];
        try {
            Files::setWorkspaceId(7);
            list($requests, $error) = $this->uploadAgainst(['end' => self::finalizingEnd([['pending' => null], ['pending' => 42], ['pending' => 100], ['pending' => 100]])], function () use ($sourceFilePath, &$reports) {
                File::uploadFile('reports/daily.csv', $sourceFilePath, [], ['progress' => function ($report) use (&$reports) {
                    $reports[] = $report;
                    if (isset($report['finalizing'])) {
                        Files::setApiKey('changed-key');
                        Files::setWorkspaceId(8);
                        Files::setBaseUrl('https://elsewhere.example.test');
                        Files::$readTimeout = 7.0;
                        Files::setHandler(function () {
                            throw new \LogicException('A repeat of the end went through a handler set while the upload finished');
                        });
                    }
                }]);
            });
        } finally {
            Files::$readTimeout = $readTimeout;
            Files::setWorkspaceId(null);
            unlink($sourceFilePath);
        }

        $this->assertNull($error);
        // A finalizing report repeats the last part's byte counts and number, but no part's bytes: part_bytes is 0.
        $finalizing = ['total_bytes' => 5, 'acknowledged_bytes' => 5, 'part_number' => 2, 'part_bytes' => 0, 'finalizing' => true];
        $this->assertSame([
            ['total_bytes' => 5, 'acknowledged_bytes' => 3, 'part_number' => 1, 'part_bytes' => 3],
            ['total_bytes' => 5, 'acknowledged_bytes' => 5, 'part_number' => 2, 'part_bytes' => 2],
            $finalizing + ['finalization_progress' => null],
            $finalizing + ['finalization_progress' => 42],
            $finalizing + ['finalization_progress' => 100],
            $finalizing + ['finalization_progress' => 100],
        ], $reports);

        $ends = self::requestsOf($requests, 'end');
        $this->assertCount(5, $ends);
        $this->assertSame(['end', 'upload-ref', 5, true], [$ends[0]['json']['action'], $ends[0]['json']['ref'], $ends[0]['json']['size'], $ends[0]['json']['async_finalize']]);
        $identity = function ($request) {
            return array_intersect_key(array_change_key_case($request['headers']), ['x-filesapi-key' => true, 'x-filesapi-auth' => true, 'x-files-workspace-id' => true, 'user-agent' => true]);
        };
        $this->assertSame(['test-key'], $identity($ends[0])['x-filesapi-key']);
        $this->assertSame(['7'], $identity($ends[0])['x-files-workspace-id']);
        $this->assertSame(['app.files.com', (float) $readTimeout], [$ends[0]['host'], (float) $ends[0]['read_timeout']]);
        foreach ($ends as $index => $end) {
            $sent = [$end['host'], $end['path'], $end['body'], $identity($end), $end['read_timeout']];
            $this->assertSame([$ends[0]['host'], $ends[0]['path'], $ends[0]['body'], $identity($ends[0]), $ends[0]['read_timeout']], $sent, 'end #' . ($index + 1));
            if ($index > 0) {
                // A pending 100 is still pending, and the waits keep growing to three seconds.
                $this->assertWaited([1, 2, 3, 3][$index - 1], $end['at'] - $ends[$index - 1]['at'], 'The wait before end #' . ($index + 1));
            }
        }

        list($again, $error) = $this->uploadAgainst(['end' => self::finalizingEnd([['pending' => null]])], function () {
            File::uploadData('reports/again.csv', 'hi');
        });
        $this->assertNull($error);
        $next = self::requestsOf($again, 'end');
        $this->assertCount(2, $next);
        $this->assertWaited(1, $next[1]['at'] - $next[0]['at'], 'The first wait of another upload');
    }

    // $gap, in seconds, is at least $seconds and well short of the next wait.
    private function assertWaited($seconds, $gap, $message)
    {
        $this->assertTrue($gap >= $seconds - 0.05 && $gap < $seconds + 0.9, $message . ': ' . $gap . ' s, not ' . $seconds . ' s');
    }

    // Files.com's progress counts only as a whole percentage, a JSON integer from 0 to 100; anything else is reported as
    // null and does not stop the wait.
    public function testUploadReportsOnlyAWholePercentageOfFilesComsProgress()
    {
        $finalizations = [];
        list($requests, $error) = $this->uploadAgainst(['end' => self::finalizingEnd([['pending' => '42'], ['pending' => 42.5], ['pending' => -1], ['pending' => 101]])], function () use (&$finalizations) {
            File::uploadData('reports/daily.csv', 'hi', [], ['progress' => function ($report) use (&$finalizations) {
                if (isset($report['finalizing'])) {
                    $finalizations[] = [$report['finalizing'], $report['finalization_progress'], $report['acknowledged_bytes']];
                }
            }]);
        });

        $this->assertNull($error);
        $this->assertSame(array_fill(0, 4, [true, null, 2]), $finalizations);
        $this->assertCount(5, self::requestsOf($requests, 'end'));
    }

    // A 202 that is not the pending finalization of the upload's ref breaks the protocol after Files.com accepted the
    // end: the outcome is unknown, so the helper throws an ApiBadResponseException saying so and sends nothing again.
    // A first end that fails is not repeated either.
    public function testAnEndAnsweredWithoutItsPendingUploadStopsWithNothingSentAgain()
    {
        $accepted = function ($body) {
            return new Response(202, ['Content-Type' => 'application/json'], $body);
        };
        $answers = [
            'a JSON list' => [$accepted('[]'), ApiBadResponseException::class],
            'a JSON string' => [$accepted('"pending"'), ApiBadResponseException::class],
            'no body' => [$accepted(''), ApiBadResponseException::class],
            'another status' => [$accepted('{"status":"completed","ref":"upload-ref"}'), ApiBadResponseException::class],
            'no status' => [$accepted('{"ref":"upload-ref"}'), ApiBadResponseException::class],
            'no ref' => [$accepted('{"status":"pending","progress":5}'), ApiBadResponseException::class],
            'another ref' => [$accepted('{"status":"pending","ref":"another-ref"}'), ApiBadResponseException::class],
            'a ref that is not a string' => [$accepted('{"status":"pending","ref":7}'), ApiBadResponseException::class],
            'a server error' => [new Response(500), ApiServerException::class],
        ];

        foreach ($answers as $case => list($answer, $class)) {
            $reports = 0;
            list($requests, $error) = $this->uploadAgainst(['end' => function () use ($answer) {
                return $answer;
            }], function () use (&$reports) {
                File::uploadData('reports/daily.csv', 'hi', [], ['progress' => function () use (&$reports) {
                    $reports++;
                }]);
            });

            $this->assertInstanceOf($class, $error, $case);
            $this->assertSame([1, 1], [count(self::requestsOf($requests, 'end')), $reports], $case);
            if ($class === ApiBadResponseException::class) {
                $this->assertSame(202, $error->getCode(), $case);
                $this->assertNotFalse(strpos($error->getMessage(), 'may still complete'), $case);
            }
        }
    }

    // Once Files.com has answered pending, an error it answers with is the upload's outcome, thrown as for any request.
    public function testUploadEndsWithTheErrorFilesComAnswersWhileFinishingIt()
    {
        $notFound = new Response(404, ['Content-Type' => 'application/json'], '{"type":"not-found","http-code":404,"error":"Not Found"}');
        list($requests, $error) = $this->uploadAgainst(['end' => self::finalizingEnd([['pending' => 42], $notFound])], function () {
            File::uploadData('reports/daily.csv', 'hi');
        });

        $this->assertInstanceOf(NotFoundException::class, $error);
        $this->assertSame([404, false], [$error->getCode(), strpos($error->getMessage(), 'may still complete')]);
        $this->assertCount(2, self::requestsOf($requests, 'end'));
    }

    // A request for the outcome that fails without an answer, or with a 429 or a 5xx, is sent again within the SDK's
    // network retries; once they are spent, the failure says the outcome is unknown and Files.com may still complete
    // the upload, as the class of exception it would have been.
    public function testARequestForTheOutcomeIsRetriedAndThenLeavesItUnknown()
    {
        $saved = [Files::$maxNetworkRetries, Files::$minNetworkRetryDelay, Files::$maxNetworkRetryDelay];
        list(Files::$maxNetworkRetries, Files::$minNetworkRetryDelay, Files::$maxNetworkRetryDelay) = [3, 0, 0];
        $unreachable = function () {
            return new ConnectException('cURL error 7: Failed to connect', new Request('POST', 'https://app.files.com/api/rest/v1/files/x'));
        };
        $pending = ['pending' => null];
        $cases = [
            'a 503, a 429 and a lost connection, then the File' => [[$pending, new Response(503), new Response(429), $unreachable()], null, 5],
            'a 503 each time' => [array_merge([$pending], array_fill(0, 4, new Response(503))), ApiServerException::class, 5],
            'no connection each time' => [array_merge([$pending], array_fill(0, 4, $unreachable())), ApiConnectException::class, 5],
        ];

        try {
            foreach ($cases as $case => list($answers, $class, $ends)) {
                list($requests, $error) = $this->uploadAgainst(['end' => self::finalizingEnd($answers)], function () {
                    File::uploadData('reports/daily.csv', 'hi');
                });

                $this->assertCount($ends, self::requestsOf($requests, 'end'), $case);
                if ($class === null) {
                    $this->assertNull($error, $case);
                } else {
                    $this->assertSame($class, get_class($error), $case);
                    $this->assertNotFalse(strpos($error->getMessage(), 'ref upload-ref'), $case);
                    $this->assertNotFalse(strpos($error->getMessage(), 'may still complete'), $case);
                    $this->assertInstanceOf($class, $error->getPrevious(), $case);
                }
            }
        } finally {
            list(Files::$maxNetworkRetries, Files::$minNetworkRetryDelay, Files::$maxNetworkRetryDelay) = $saved;
        }
    }

    // What the progress callback throws while Files.com finishes the upload stops the wait at once and is thrown as it
    // was; nothing more is sent.
    public function testAProgressCallbackThrowingWhileFilesComFinishesTheUploadStopsTheWait()
    {
        $stop = new \RuntimeException('stop waiting');
        list($requests, $error) = $this->uploadAgainst(['end' => self::finalizingEnd([['pending' => 42], ['pending' => 43]])], function () use ($stop) {
            File::uploadData('reports/daily.csv', 'hi', [], ['progress' => function ($report) use ($stop) {
                if (isset($report['finalizing'])) {
                    throw $stop;
                }
            }]);
        });

        $this->assertSame($stop, $error);
        $this->assertCount(1, self::requestsOf($requests, 'end'));
    }

    // An end answered with $answers in order, one an attempt: ['pending' => progress] for 202 pending (progress left
    // out when null), or a Response or an exception as given; after them, 201 with the File.
    private static function finalizingEnd(array $answers)
    {
        return function ($request, $attempt) use ($answers) {
            if ($attempt > count($answers)) {
                return new Response(201, ['Content-Type' => 'application/json'], '{"path": "reports/daily.csv"}');
            }

            $answer = $answers[$attempt - 1];
            if (is_array($answer)) {
                $body = ['status' => 'pending', 'ref' => 'upload-ref'];
                if ($answer['pending'] !== null) {
                    $body['progress'] = $answer['pending'];
                }

                return new Response(202, ['Content-Type' => 'application/json'], json_encode($body));
            }

            return $answer;
        };
    }

    // A local file holding $data, for an upload test to remove.
    private function uploadSource($data)
    {
        $path = tempnam(sys_get_temp_dir(), 'files-upload');
        file_put_contents($path, $data);
        return $path;
    }

    // Runs $upload against uploadService($service) with the API at https://app.files.com, and returns the requests it
    // sent and what it threw (null when it returned).
    private function uploadAgainst(array $service, $upload)
    {
        Files::setBaseUrl('https://app.files.com');
        Files::setApiKey('test-key');
        $requests = [];
        Files::setHandler($this->uploadService($requests, $service));
        $error = null;
        try {
            $upload();
        } catch (\Exception $e) {
            $error = $e;
        }
        return [$requests, $error];
    }

    // The API and storage the upload helpers' tests run against, as a Guzzle handler, with $service setting how it
    // answers. A request for a part is granted the part it asks for: ref upload-ref, partsize bytes (3 unless given),
    // and the fields of grant. It can come as documented (POST /file_actions/begin_upload/{path}, answered with the
    // list parts gives, from the part number and that part, or else that part alone) or as the helpers before
    // begin_upload sent it (POST /files/{path} with action=put, answered with the part alone), so that either reaches
    // what a test is about. A storage request is answered by storage, given the request and its attempt number (with a
    // response, or an exception it fails with; 200 with an ETag by default), and the end of the upload (POST
    // /files/{path}, action=end) by end (201 by default). fail_first names the kinds of request (begin, storage, end)
    // whose first attempt cannot connect. Every request is kept in $requests; a 21st request for a part is refused, so
    // that a helper that never ends stops.
    private function uploadService(array &$requests, array $service)
    {
        $service += ['partsize' => 3, 'grant' => [], 'parts' => null, 'storage' => null, 'end' => null, 'fail_first' => []];
        $attempts = ['begin' => 0, 'storage' => 0, 'end' => 0];
        return function ($request, array $options) use (&$requests, &$attempts, $service) {
            $body = (string) $request->getBody();
            $json = json_decode($body, true);
            $legacy = is_array($json) && isset($json['action']) && $json['action'] === 'put';
            if ($request->getUri()->getHost() === 'storage.example.test') {
                $kind = 'storage';
            } elseif ($legacy || strpos($request->getUri()->getPath(), '/file_actions/begin_upload/') !== false) {
                $kind = 'begin';
            } else {
                $kind = 'end';
            }
            $requests[] = [
                'kind' => $kind,
                'method' => $request->getMethod(),
                'path' => $request->getUri()->getPath(),
                'headers' => $request->getHeaders(),
                'body' => $body,
                'json' => $json,
                'options' => array_keys($options),
                'host' => $request->getUri()->getHost(),
                'read_timeout' => isset($options['read_timeout']) ? $options['read_timeout'] : null,
                'at' => microtime(true),
            ];
            $attempt = ++$attempts[$kind];
            if ($attempt === 1 && in_array($kind, $service['fail_first'], true)) {
                return Create::rejectionFor(new ConnectException('cURL error 7: Failed to connect', $request));
            }

            if ($kind === 'storage' || $kind === 'end') {
                if ($service[$kind]) {
                    $answer = call_user_func($service[$kind], $request, $attempt);
                } else {
                    $answer = $kind === 'end'
                        ? new Response(201, ['Content-Type' => 'application/json'], '{}')
                        : new Response(200, ['ETag' => '"etag-' . $attempt . '"']);
                }
                return $answer instanceof \Exception ? Create::rejectionFor($answer) : Create::promiseFor($answer);
            }

            if ($attempt > 20) {
                throw new \LengthException('More than 20 parts were requested');
            }
            $number = isset($json['part']) ? $json['part'] : 1;
            $part = array_merge([
                'http_method' => 'PUT',
                'part_number' => $number,
                'partsize' => $service['partsize'],
                'ref' => 'upload-ref',
                'upload_uri' => 'https://storage.example.test/part-' . $number . '?X-Amz-Signature=signed',
            ], $service['grant']);
            $parts = $service['parts'] ? call_user_func($service['parts'], $number, $part) : [$part];
            return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], json_encode($legacy ? $parts[0] : $parts)));
        };
    }

    private static function requestsOf(array $requests, $kind)
    {
        return array_values(array_filter($requests, function ($request) use ($kind) {
            return $request['kind'] === $kind;
        }));
    }

    private function uploadPartResponse($partNumber)
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([[
            'http_method' => 'PUT',
            'part_number' => $partNumber,
            'partsize' => 3,
            'path' => '_/Workspaces/123/reports/daily.csv',
            'ref' => 'upload-ref',
            'upload_uri' => 'https://storage.example.test/part-' . $partNumber . '?X-Amz-Signature=signed',
        ]]));
    }

    public function testNotFound()
    {
        Files::setApiKey('test-key');
        $mock = new MockHandler([
            new Response(404, [], '{
        "type": "not-found",
        "http-code": 404,
        "error": "Not Found.  This may be related to your permissions."
      }')
        ]);
        Files::setHandler($mock);

        try {
            Folder::listFor('/missing', [ 'sort_by' => [ 'path' => 'desc' ] ]);
            $this->fail('Expected exception was not thrown');
        } catch (\Files\Exception\NotFoundException $error) {
            $this->assertEquals($error->getError(), 'Not Found.  This may be related to your permissions.');
            $this->assertEquals($error->getType(), 'not-found');
            $this->assertEquals($error->getHttpCode(), 404);
        }
    }
}
