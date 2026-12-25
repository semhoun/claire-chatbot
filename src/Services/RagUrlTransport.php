<?php

declare(strict_types=1);

namespace App\Services;

use React\Dns\Config\Config;
use React\Dns\Model\Message;
use React\Dns\RecordNotFoundException;
use React\Dns\Resolver\Factory;
use React\EventLoop\StreamSelectLoop;
use RuntimeException;
use Throwable;

use function React\Promise\all;

class RagUrlTransport
{
    public const int MAX_BYTES = 2 * 1024 * 1024;

    /** @return list<string> */
    public function resolve(string $host, float $deadline): array
    {
        // dns_get_record() can block beyond the entire transfer budget.
        $loop = new StreamSelectLoop();
        $resolver = (new Factory())->create(Config::loadSystemConfigBlocking(), $loop);
        $queries = [];
        foreach ([Message::TYPE_A, Message::TYPE_AAAA] as $type) {
            $queries[] = $resolver->resolveAll($host, $type)->catch(static function (Throwable $error): array {
                if ($error instanceof RecordNotFoundException && $error->getCode() === Message::RCODE_OK) {
                    return [];
                }
                throw $error;
            });
        }

        $addresses = null;
        $pending = all($queries);
        $timer = $loop->addTimer(max(0, $deadline - hrtime(true) / 1e9), $loop->stop(...));
        $pending->then(static function (array $results) use (&$addresses): void {
            $addresses = array_merge(...$results);
        }, static function (): void {
            // Do not surface DNS errors containing hostnames.
        })->finally(static function () use ($loop, $timer, $queries): void {
            $loop->cancelTimer($timer);
            foreach ($queries as $query) {
                $query->cancel();
            }
        });
        $loop->run();
        $pending->cancel();
        if ($addresses === null) {
            throw new RuntimeException('RAG DNS lookup failed.');
        }
        return $addresses;
    }

    /** @return array{status:int,location:string,body:string} */
    public function get(
        string $url,
        string $host,
        int $port,
        string $ip,
        float $timeout,
        int $maxBytes = self::MAX_BYTES,
    ): array {
        if (! extension_loaded('curl')) {
            throw new RuntimeException('RAG URL fetching requires ext-curl.');
        }

        $body = '';
        $location = '';
        $headerBytes = 0;
        $pinnedIp = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            // Environment proxies must not bypass the validated destination IP.
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_RESOLVE => filter_var($host, FILTER_VALIDATE_IP)
                ? []
                : [sprintf('%s:%d:%s', $host, $port, $pinnedIp)],
            CURLOPT_CONNECTTIMEOUT_MS => clamp((int) ($timeout * 1000), 1, 5000),
            CURLOPT_TIMEOUT_MS => max(1, (int) ($timeout * 1000)),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'ClaireBot/1.0',
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, $maxBytes): int {
                if (strlen($body) + strlen($chunk) > $maxBytes) {
                    return 0;
                }

                $body .= $chunk;
                return strlen($chunk);
            },
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (
                &$location, &$headerBytes, $maxBytes
            ): int {
                $headerBytes += strlen($line);
                if ($headerBytes > 32768) {
                    return 0;
                }

                if (str_starts_with(strtolower($line), 'location:')) {
                    $location = trim(substr($line, 9));
                }

                if (str_starts_with(strtolower($line), 'content-length:')
                    && (float) trim(substr($line, 15)) > $maxBytes) {
                    return 0;
                }

                return strlen($line);
            },
        ];
        $status = $this->execute($options);
        return ['status' => $status, 'location' => $location, 'body' => $body];
    }

    /** @param array<int, mixed> $options */
    protected function execute(array $options): int
    {
        $handle = curl_init();
        try {
            if (! curl_setopt_array($handle, $options)) {
                throw new RuntimeException('Cannot configure HTTP transfer.');
            }
            if (curl_exec($handle) === false) {
                throw new RuntimeException('RAG transfer failed or exceeded its limits.');
            }

            return curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        } finally {
            unset($handle);
        }
    }
}
