<?php declare(strict_types=1);

namespace Conciar\Shopware\Connection;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Conciar's API for Shopware shops (shopware/v1). */
class Api
{
    /** Set while the merchant has to do something: `reconnect` or `subscription`. */
    public const PROBLEM = 'problem';

    public readonly string $url;

    private Client $http;

    public function __construct(
        private readonly State $state,
        private readonly Vault $vault,
        #[Autowire('%env(default:conciar.api_url:CONCIAR_API_URL)%')] string $url,
    ) {
        $this->url = rtrim($url, '/');
        $this->http = new Client(['allow_redirects' => false, 'http_errors' => false, 'connect_timeout' => 5]);
    }

    /** @return array<string, mixed> */
    public function get(string $path, array $query = [], float $timeout = 20): array
    {
        return $this->call('GET', $path, [RequestOptions::QUERY => $query], $timeout);
    }

    /** @return array<string, mixed> */
    public function post(string $path, array $body, float $timeout = 30): array
    {
        return $this->call('POST', $path, [RequestOptions::JSON => $body], $timeout);
    }

    public function delete(string $path): void
    {
        $this->call('DELETE', $path, [], 15);
    }

    public function upload(string $path, array $fields, string $file, string $filename): array
    {
        $parts = [['name' => 'file', 'contents' => $file, 'filename' => $filename]];
        foreach ($fields as $name => $value) {
            $parts[] = ['name' => $name, 'contents' => (string) $value];
        }

        return $this->call('POST', $path, [RequestOptions::MULTIPART => $parts], 60);
    }

    private function call(string $method, string $path, array $options, float $timeout): array
    {
        $token = $this->token($timeout);
        try {
            try {
                $answer = $this->request($method, '/shopware/v1/' . $path, $options, $timeout, $token);
            } catch (ApiException $e) {
                if ($e->status !== 401) {
                    throw $e;
                }
                // Another process may have renewed the token in between: read it again, once.
                $answer = $this->request($method, '/shopware/v1/' . $path, $options, $timeout, $this->token($timeout, $token));
            }
        } catch (ApiException $e) {
            if ($e->status === 401 || $e->reason === 'not_connected') {
                $this->problem('reconnect');
            } elseif ($e->status === 402) {
                $this->problem('subscription');
            }
            throw $e;
        }
        if ($this->state->get(self::PROBLEM)) {
            $this->state->forget(self::PROBLEM);
        }

        return $answer;
    }

    /** Any request to Conciar. @return array<string, mixed> */
    public function request(string $method, string $path, array $options = [], float $timeout = 20, ?string $token = null): array
    {
        $options[RequestOptions::TIMEOUT] = $timeout;
        $options[RequestOptions::CONNECT_TIMEOUT] = min(5, $timeout);
        $options[RequestOptions::HEADERS] = ['Accept' => 'application/json', 'User-Agent' => 'ConciarShopware']
            + ($token ? ['Authorization' => 'Bearer ' . $token] : []);

        try {
            $response = $this->http->request($method, $this->url . $path, $options);
        } catch (GuzzleException $e) {
            throw new ApiException('Conciar could not be reached. Try again in a moment.', 0, 'unreachable', ['detail' => $e->getMessage()]);
        }

        $status = $response->getStatusCode();
        $data = json_decode((string) $response->getBody(), true);
        if ($status < 200 || $status >= 300 || !\is_array($data)) {
            $data = \is_array($data) ? $data : [];
            throw new ApiException(
                (string) (($data['message'] ?? '') ?: 'Conciar could not handle this request. Try again in a moment.'),
                $status >= 200 && $status < 300 ? 502 : $status,
                (string) ($data['code'] ?? $data['error'] ?? 'http_' . $status),
                $data,
            );
        }

        return $data;
    }

    /**
     * A token that is valid now. A refresh token works once, so only one process may use it: the
     * others wait for its result, no longer than their own request may take.
     */
    private function token(float $patience, ?string $rejected = null): string
    {
        $until = microtime(true) + min(10, $patience);
        do {
            $tokens = $this->vault->read();
            if (!$tokens) {
                $this->problem('reconnect');
                throw new ApiException('This shop is not connected to Conciar.', 401, 'not_connected');
            }
            if ($tokens['access'] !== $rejected && $tokens['expires'] > time() + 60) {
                return $tokens['access'];
            }
            if ($lock = $this->state->lock('token', 45)) {
                try {
                    return $this->refresh($rejected);
                } finally {
                    $this->state->unlock('token', $lock);
                }
            }
            usleep(300000);
        } while (microtime(true) < $until);

        throw new ApiException('Conciar could not be reached. Try again in a moment.', 0, 'busy');
    }

    private function refresh(?string $rejected, int $margin = 60): string
    {
        // Someone may have finished renewing just before this process got the lock.
        $tokens = $this->vault->read();
        if (!$tokens) {
            throw new ApiException('This shop is not connected to Conciar.', 401, 'not_connected');
        }
        if ($tokens['access'] !== $rejected && $tokens['expires'] > time() + $margin) {
            return $tokens['access'];
        }

        try {
            $answer = $this->request('POST', '/oauth/token', [RequestOptions::JSON => [
                'grant_type' => 'refresh_token',
                'client_id' => $tokens['client_id'],
                'refresh_token' => $tokens['refresh'],
            ]]);
        } catch (ApiException $e) {
            if (\in_array($e->status, [400, 401], true)) {
                $this->problem('reconnect');
                throw new ApiException('The connection to Conciar has ended. Connect again.', 401, 'not_connected');
            }
            throw $e;
        }

        return $this->store($answer, $tokens['client_id']);
    }

    /** Keeps the answer of oauth/token and gives its access token. */
    public function store(array $answer, string $clientId): string
    {
        $this->vault->save([
            'client_id' => $clientId,
            'access' => $answer['access_token'],
            'refresh' => $answer['refresh_token'],
            'expires' => time() + (int) $answer['expires_in'],
        ]);

        return $answer['access_token'];
    }

    /** Renews long before the refresh token ends (30 days), so a quiet shop stays connected. */
    public function keepAlive(): void
    {
        $tokens = $this->vault->read();
        if ($tokens && $tokens['expires'] < time() + 7 * 86400 && ($lock = $this->state->lock('token', 45))) {
            try {
                $this->refresh(null, 7 * 86400);
            } finally {
                $this->state->unlock('token', $lock);
            }
        }
    }

    private function problem(string $what): void
    {
        if ($this->state->get(self::PROBLEM) !== $what) {
            $this->state->set(self::PROBLEM, $what);
        }
    }
}
