<?php

declare(strict_types=1);

namespace Lyn\Routing;

use JsonException;
use Lyn\Http\Response;
use Lyn\Integration\Islands;
use Lyn\Runtime\RpcError;
use Lyn\Runtime\ServerRegistry;
use ReflectionFunction;
use Throwable;

/**
 * Answers the project's JSON endpoints: plain functions with #[Route].
 *
 *     #[Route('/api/loans/{id}')]
 *     function loan(int $id): array { ... }              // GET /api/loans/7
 *
 *     #[Route('/api/loans', method: 'POST')]
 *     function applyForLoan(int $configId, float $amount): array { ... }
 *                                                        // POST /api/loans {"configId": 2, "amount": 5000}
 *
 * {param}s in the path fill the parameters of the same name. The other parameters come from the query string
 * for GET and DELETE, and from the keys of a JSON object body for POST, PUT and PATCH, which must be sent with
 * Content-Type: application/json (so a form on another site can't post to them). Values are converted to and
 * checked against the parameter types: a bad one is a 400.
 *
 * The return value is sent as JSON with status 200; null sends 204 No Content; a Lyn\Http\Response is sent as
 * it is (Response::json($data, 201) chooses the status). Throw RpcError('Not found', 404) to answer with an
 * error: the body is {"error": "Not found"}, plus "data" if given. Other exceptions are a 500 (with the
 * message only in debug mode) and go to the logger configured on ServerRegistry.
 *
 * Endpoints are public URLs: check who is asking inside each one (or with middleware in Laravel).
 */
final class Endpoints
{
    public function __construct(private readonly Islands $islands)
    {
    }

    /**
     * The endpoint's response, or null when no endpoint answers this request (a page may, or nothing: 404).
     *
     * @param array<string, mixed> $query the parsed query string
     * @param array<string, string> $headers lowercase names
     */
    public function handle(string $method, string $path, array $query = [], array $headers = [], string $body = ''): ?Response
    {
        $method = strtoupper($method);
        $this->islands->boot();
        $routes = $this->islands->project()->routes();
        if ($routes->endpoints() === []) {
            return null;
        }
        $matches = $routes->matchEndpoints($path);
        if ($matches === []) {
            return null;
        }
        $wanted = $method === 'HEAD' ? 'GET' : $method;
        if (!isset($matches[$wanted])) {
            if ($wanted === 'GET') {
                return null; // a page may have this URL
            }
            $allow = array_keys($matches);
            if (!isset($matches['GET']) && $routes->match($path, $query) !== null) {
                $allow[] = 'GET';
            }
            if (in_array('GET', $allow, true)) {
                $allow[] = 'HEAD';
            }
            $allow = implode(', ', $allow);
            return $method === 'OPTIONS'
                ? new Response(204, ['Allow' => $allow], '')
                : self::error(405, 'Method Not Allowed', ['Allow' => $allow]);
        }

        [$endpoint, $args] = $matches[$wanted];
        $response = $this->call($endpoint, $args, $query, $headers, $body);
        return $method === 'HEAD' ? new Response($response->status, $response->headers, '') : $response;
    }

    /**
     * @param array<string, mixed> $args from the path
     * @param array<string, mixed> $query
     * @param array<string, string> $headers
     */
    private function call(EndpointRoute $endpoint, array $args, array $query, array $headers, string $body): Response
    {
        $label = "{$endpoint->method} {$endpoint->path}";
        $fromPath = array_flip($endpoint->placeholders);

        if ($endpoint->takesBody()) {
            $contentType = strtolower(trim(explode(';', $headers['content-type'] ?? '')[0]));
            if ($contentType !== 'application/json' && !str_ends_with($contentType, '+json')) {
                return self::error(415, 'Send the body as JSON, with Content-Type: application/json');
            }
            $length = $headers['content-length'] ?? null;
            if (strlen($body) > ServerRegistry::maxBodyBytes() || ($length !== null && (int) $length > ServerRegistry::maxBodyBytes())) {
                return self::error(413, 'Request body is too large');
            }
            $data = [];
            if (trim($body) !== '') {
                try {
                    $data = json_decode($body, true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
                } catch (JsonException) {
                    return self::error(400, 'Invalid JSON in request body');
                }
                if (!is_array($data) || ($data !== [] && array_is_list($data))) {
                    return self::error(400, 'The body must be a JSON object whose keys are the parameters');
                }
            }
            $missing = [];
            foreach ($endpoint->params as $param) {
                if (!isset($fromPath[$param['name']]) && !$param['optional'] && !$param['variadic'] && !array_key_exists($param['name'], $data)) {
                    $missing[] = "\"{$param['name']}\"";
                }
            }
            if ($missing !== []) {
                return self::error(400, 'Missing ' . self::join($missing) . ' in the request body');
            }
            foreach ($data as $key => $value) {
                if (isset($fromPath[$key])) {
                    return self::error(400, "\"{$key}\" comes from the path, not the request body");
                }
                $args[$key] = $value;
            }
        } else {
            $missing = [];
            $invalid = [];
            foreach ($endpoint->params as $param) {
                $name = $param['name'];
                if (isset($fromPath[$name])) {
                    continue;
                }
                if (!array_key_exists($name, $query)) {
                    if (!$param['optional'] && !$param['variadic']) {
                        $missing[] = "'{$name}'";
                    }
                    continue;
                }
                $value = PageRoute::cast($query[$name], $param['type']);
                if ($value === null) {
                    $invalid[] = "Query parameter '{$name}' must be " . self::describe($param['type']);
                    continue;
                }
                $args[$name] = $value;
            }
            if ($missing !== [] || $invalid !== []) {
                $problems = $missing === [] ? [] : ['Missing query parameter' . (count($missing) > 1 ? 's ' : ' ') . self::join($missing)];
                return self::error(400, implode('. ', [...$problems, ...$invalid]));
            }
        }

        try {
            $this->islands->project()->requireSymbol($endpoint->function);
            $ref = new ReflectionFunction($endpoint->function);
            $req = new \Lyn\Http\Request($endpoint->method, $endpoint->path, $query, $headers, $body, [], (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));
            return \Lyn\Http\Attributes::wrapHttp($ref, $req, function () use ($label, $ref, $args, $endpoint): Response {
                try {
                    $result = $ref->invokeArgs(ServerRegistry::bindNamed($label, $ref, $args));
                } catch (RpcError $e) {
                    return self::rpcError($e);
                } catch (Throwable $e) {
                    $mapped = ServerRegistry::mapException($e);
                    if ($mapped !== null) {
                        return self::rpcError($mapped);
                    }
                    ServerRegistry::report($e, $endpoint->function);
                    return self::error(500, ServerRegistry::isDebug()
                        ? get_class($e) . ': ' . $e->getMessage() . ' (' . ServerRegistry::location($e) . ')'
                        : 'Internal Server Error');
                }

                if ($result instanceof Response) {
                    return $result;
                }
                if ($result === null) {
                    return new Response(204, ['Cache-Control' => 'no-store'], '');
                }
                try {
                    return Response::json($result);
                } catch (JsonException $e) {
                    ServerRegistry::report($e, $endpoint->function);
                    return self::error(500, ServerRegistry::isDebug()
                        ? "The return value of {$endpoint->function}() can't be encoded as JSON: {$e->getMessage()}"
                        : 'Internal Server Error');
                }
            }, isPage: false);
        } catch (RpcError $e) {
            return self::rpcError($e);
        } catch (Throwable $e) {
            $mapped = ServerRegistry::mapException($e);
            if ($mapped !== null) {
                return self::rpcError($mapped);
            }
            ServerRegistry::report($e, $endpoint->function);
            return self::error(500, ServerRegistry::isDebug()
                ? get_class($e) . ': ' . $e->getMessage() . ' (' . ServerRegistry::location($e) . ')'
                : 'Internal Server Error');
        }
    }

    private static function rpcError(RpcError $e): Response
    {
        $body = ['error' => $e->getMessage()];
        if ($e->data !== null) {
            $body['data'] = $e->data;
        }
        return Response::json($body, $e->status);
    }

    /** @param array<string, string> $headers */
    private static function error(int $status, string $message, array $headers = []): Response
    {
        return Response::json(['error' => $message], $status, $headers);
    }

    /** @param list<string> $items 'a', 'b' and 'c' */
    private static function join(array $items): string
    {
        $last = array_pop($items);
        return $items === [] ? (string) $last : implode(', ', $items) . ' and ' . $last;
    }

    /** int => 'an integer', ?string => 'a string', int|float => 'an integer or a number' */
    private static function describe(string $type): string
    {
        $names = [
            'int' => 'an integer', 'float' => 'a number', 'bool' => 'true or false (1, 0, true, false, yes, no, on, off)',
            'array' => 'an array (name[]=a&name[]=b)', 'string' => 'a string', 'true' => 'true', 'false' => 'false',
        ];
        $parts = [];
        foreach (explode('|', $type) as $t) {
            $t = strtolower(ltrim(trim($t), '?\\'));
            if (isset($names[$t])) {
                $parts[] = $names[$t];
            }
        }
        return $parts === [] ? 'of type ' . $type : implode(' or ', array_unique($parts));
    }
}
