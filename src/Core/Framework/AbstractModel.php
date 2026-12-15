<?php

namespace App\Core\Framework;

use App\Contracts\ApiClientInterface;
use App\Exception\ApiException;

/**
 * @phpstan-consistent-constructor
 */
abstract class AbstractModel
{
    /** @var object|null */
    protected $dto;

    protected ApiClientInterface $client;

    protected string $dataSource = 'unknown';

    public function __construct(?object $dto, ApiClientInterface $client)
    {
        $this->dto = $dto;
        $this->client = $client;
    }

    /**
     * Concrete classes must decide how to instantiate themselves.
     * Typical child:
     *   protected static function newInstance(?object $dto, ApiClientInterface $client): static
     *   {
     *       return new static($dto, $client);
     *   }
     */
    abstract protected static function newInstance(?object $dto, ApiClientInterface $client): static;

    // -----------------------------
    // Static helpers (no instantiation)
    // -----------------------------

    protected static function getResourcePath(): string
    {
        $className = (new \ReflectionClass(static::class))->getShortName();
        return self::toSnakeCase($className) . 's';
    }

    /**
     * @return class-string
     */
    protected static function getDtoClass(): string
    {
        $className = (new \ReflectionClass(static::class))->getShortName();
        $dtoClass = "App\\DTO\\{$className}DTO";

        if (!class_exists($dtoClass)) {
            throw new \RuntimeException(
                "Default DTO class {$dtoClass} does not exist. Override getDtoClass in " . static::class
            );
        }
        return $dtoClass;
    }

    /**
     * @return class-string|null
     */
    protected static function getCreateDtoClass(): ?string
    {
        $className = (new \ReflectionClass(static::class))->getShortName();
        $createDtoClass = "App\\DTO\\Create{$className}DTO";
        return class_exists($createDtoClass) ? $createDtoClass : null;
    }

    private static function toSnakeCase(string $input): string
    {
        return strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $input));
    }

    private static function appendQueryParam(string $url, string $key, string $value): string
    {
        $separator = str_contains($url, '?') ? '&' : '?';
        return $url . $separator . rawurlencode($key) . '=' . rawurlencode($value);
    }

    // -----------------------------
    // Instance getters
    // -----------------------------

    public function getId(): ?string
    {
        if (!$this->dto || !property_exists($this->dto, 'id')) {
            throw new \RuntimeException("DTO is null or missing 'id' property in " . static::class);
        }
        /** @phpstan-ignore-next-line */
        return $this->dto->id;
    }

    public function getName(): ?string
    {
        /** @phpstan-ignore-next-line */
        return $this->dto && property_exists($this->dto, 'name') ? $this->dto->name : null;
    }

    public function isArchived(): bool
    {
        /** @phpstan-ignore-next-line */
        return $this->dto && property_exists($this->dto, 'archivedAt') && $this->dto->archivedAt !== null;
    }

    public function getDTO(): ?object
    {
        return $this->dto;
    }

    public function getDataSource(): string
    {
        return $this->dataSource;
    }

    // -----------------------------
    // Static CRUD
    // -----------------------------

    /**
     * @return static|null
     * @throws ApiException
     */
    public static function find(string $id, ApiClientInterface $client, bool $throwOnError = false): ?static
    {
        $path = static::getResourcePath();
        $url = "{$path}/{$id}";
        $response = $client->get($url);

        if (!$response->isSuccessful()) {

            if ($throwOnError) {
                throw new ApiException(
                    "Failed to find resource at {$path}/{$id}.",
                    self::buildResponseErrorContext($response)
                );
            }
            return null;
        }

        if (empty($response->data)) {
            return null;
        }

        $dtoClass = static::getDtoClass();
        /** @var object $dto */
        $dto = $dtoClass::fromArray($response->data);

        $model = static::newInstance($dto, $client);
        $model->dataSource = $response->source;

        return $model;
    }

    /**
     * @phpstan-return list<static>
     * @throws ApiException
     */
    public static function all(ApiClientInterface $client, bool $throwOnError = false): array
    {
        $path = static::getResourcePath();
        $items = [];
        $dtoClass = static::getDtoClass();
        $listKey = static::getListKey();
        $url = self::appendQueryParam($path, 'per_page', '100');
        $seenUrls = [];

        while ($url !== '') {
            if (isset($seenUrls[$url])) {
                break;
            }
            $seenUrls[$url] = true;

            $response = $client->get($url);

            if (!$response->isSuccessful()) {
                if ($throwOnError) {
                    throw new ApiException(
                        "Failed to list resources at {$url}.",
                        self::buildResponseErrorContext($response)
                    );
                }
                return $items;
            }

            $data = is_array($response->data) ? $response->data : [];
            $rows = $data[$listKey] ?? [];
            if (!is_array($rows)) {
                return $items;
            }

            foreach ($rows as $item) {
                /** @var object $dto */
                $dto = $dtoClass::fromArray($item);
                $items[] = static::newInstance($dto, $client);
            }

            $nextUrl = $data['links']['next'] ?? null;
            $url = is_string($nextUrl) && trim($nextUrl) !== '' ? trim($nextUrl) : '';
        }

        return $items;
    }

    /**
     * @param array<string,mixed>|object|null $data  DTO with toArray(), assoc array, or null for empty body
     * @return static|null
     * @throws ApiException
     */
    public static function create($data, ApiClientInterface $client): ?static
    {
        $path = static::getResourcePath();
        $createDtoClass = static::getCreateDtoClass();

        // If it's an object with toArray(), prefer it. Allow null (bodyless endpoints).
        $payload = [];
        if (is_object($data) && method_exists($data, 'toArray')) {
            /** @var array<string,mixed> $payload */
            $payload = $data->toArray();
        } elseif (is_array($data)) {
            /** @var array<string,mixed> $payload */
            $payload = $data;
        }

        $response = $client->post($path, $payload);

        if (!$response->isSuccessful()) {
            throw new ApiException(
                "Failed to create resource at {$path}.",
                array_merge(
                    self::buildResponseErrorContext($response),
                    ['serialized_obj' => $payload]
                )
            );
        }

        if (isset($response->data['errors'])) {
            $errordata = $response->data['errors'];
            throw new ApiException("API validation error at {$path}.", [
                'errors' => $response->data['errors'],
                'serialized_obj' => $payload,
            ]);
        }

        if (empty($response->data)) {
            // Some APIs return 201 with no body; signal "nothing to hydrate"
            return null;
        }

        $dtoClass = static::getDtoClass();
        /** @var object $dto */
        $dto = $dtoClass::fromArray($response->data);

        return static::newInstance($dto, $client);
    }

    /**
     * @param array<string,mixed>|null $data
     * @return static|null
     * @throws ApiException
     */
    public static function update(string $id, ?array $data, ApiClientInterface $client): ?static
    {
        $path = static::getResourcePath();
        $payload = $data ?? [];

        $response = $client->put("{$path}/{$id}", $payload);
    
        // echo "<pre>";
        // print_r($payload);
        // echo "</pre>";
        // echo "<pre>";
        // print_r($response);
        // echo "</pre>";
        // die();
    
        if (!$response->isSuccessful()) {
            throw new ApiException(
                "Failed to update resource at {$path}/{$id}.",
                array_merge(
                    self::buildResponseErrorContext($response),
                    ['serialized_obj' => $payload]
                )
            );
        }

        if (isset($response->data['errors'])) {
            throw new ApiException("API validation error at {$path}/{$id}.", [
                'errors' => $response->data['errors'],
                'serialized_obj' => $payload,
            ]);
        }

        if (empty($response->data)) {
            // Bodyless success (e.g., 204)
            return null;
        }

        $dtoClass = static::getDtoClass();
        /** @var object $dto */
        $dto = $dtoClass::fromArray($response->data);

        return static::newInstance($dto, $client);
    }

    /**
     * @param array<string,mixed>|null $data
     * @return static|null
     * @throws ApiException
     */
    public static function patch(string $id, ?array $data, ApiClientInterface $client): ?static
    {
        $path = static::getResourcePath();
        $payload = $data ?? [];

        $response = $client->patch("{$path}/{$id}", $payload);

        if (!$response->isSuccessful()) {
            throw new ApiException(
                "Failed to patch resource at {$path}/{$id}.",
                array_merge(
                    self::buildResponseErrorContext($response),
                    ['serialized_obj' => $payload]
                )
            );
        }

        if (isset($response->data['errors'])) {
            throw new ApiException("API validation error at {$path}/{$id}.", [
                'errors' => $response->data['errors'],
                'serialized_obj' => $payload,
            ]);
        }

        if (empty($response->data)) {
            return null;
        }

        $dtoClass = static::getDtoClass();
        /** @var object $dto */
        $dto = $dtoClass::fromArray($response->data);

        return static::newInstance($dto, $client);
    }

    /**
     * @throws ApiException
     */
    public static function delete(string $id, ApiClientInterface $client): bool
    {
        $path = static::getResourcePath();
        $response = $client->post("{$path}/{$id}/archive", []);

        if (!$response->isSuccessful()) {
            throw new ApiException(
                "Failed to delete resource at {$path}/{$id}.",
                self::buildResponseErrorContext($response)
            );
        }

        return true;
    }

    /**
     * @return static|null
     * @throws ApiException
     */
    public static function findFromUrl(string $url, ApiClientInterface $client, bool $throwOnError = true): ?static
    {
        $response = $client->get($url);

        if (!$response->isSuccessful()) {
            if ($throwOnError) {
                throw new ApiException(
                    "Failed to find resource at {$url}.",
                    self::buildResponseErrorContext($response)
                );
            }
            return null;
        }

        if (empty($response->data)) {
            return null;
        }

        $dtoClass = static::getDtoClass();
        /** @var object $dto */
        $dto = $dtoClass::fromArray($response->data);

        return static::newInstance($dto, $client);
    }

    /**
     * Busca usando uma query string do próprio Cliniko (ex.: "?sort=...&order=...&q[]=...").
     * Retorna o primeiro item da lista ou null.
     *
     * @return static|null
     * @throws ApiException
     */
    public static function queryOneByQueryString(string $query, ApiClientInterface $client, bool $throwOnError = false): ?static
    {
      
        if ($query !== '' && $query[0] !== '?') {
            $query = '?' . $query;
        }

        $path = static::getResourcePath();
        $url = "{$path}{$query}";
        $response = $client->get($url);

        if (!$response->isSuccessful()) {
            if ($throwOnError) {
                throw new ApiException(
                    "Failed to query resources at {$path}{$query}.",
                    self::buildResponseErrorContext($response)
                );
            }
            return null;
        }

        $listKey = static::getListKey();                // ex.: 'bookings'
        $rows = $response->data[$listKey] ?? [];

        if (!is_array($rows) || empty($rows)) {
            return null;
        }

        $dtoClass = static::getDtoClass();
        /** @var object $dto */
        $dto = $dtoClass::fromArray($rows[0]);

        return static::newInstance($dto, $client);
    }

    /**
     * Busca usando uma query string do próprio Cliniko (ex.: "?sort=...&order=...&q[]=...").
     * Retorna todos os itens da página (array de instâncias).
     *
     * @phpstan-return list<static>
     * @throws ApiException
     */
    public static function queryManyByQueryString(string $query, ApiClientInterface $client, bool $throwOnError = false): array
    {
        // garante que começa com '?'
        if ($query !== '' && $query[0] !== '?') {
            $query = '?' . $query;
        }

        $path = static::getResourcePath();
        $response = $client->get("{$path}{$query}");

        if (!$response->isSuccessful()) {
            if ($throwOnError) {
                throw new ApiException(
                    "Failed to query resources at {$path}{$query}.",
                    self::buildResponseErrorContext($response)
                );
            }
            return [];
        }

        $listKey = static::getListKey();                // ex.: 'bookings'
        $rows = $response->data[$listKey] ?? [];

        if (!is_array($rows) || empty($rows)) {
            return [];
        }

        $dtoClass = static::getDtoClass();
        $items = [];

        foreach ($rows as $row) {
            /** @var object $dto */
            $dto = $dtoClass::fromArray($row);
            $items[] = static::newInstance($dto, $client);
        }

        return $items;
    }

    /**
     * Hydrates a collection directly from a full Cliniko collection URL.
     *
     * @phpstan-return list<static>
     * @throws ApiException
     */
    public static function queryManyByUrl(string $url, ApiClientInterface $client, bool $throwOnError = false): array
    {
        $response = $client->get(trim($url));

        if (!$response->isSuccessful()) {
            if ($throwOnError) {
                throw new ApiException(
                    "Failed to query resources at {$url}.",
                    self::buildResponseErrorContext($response)
                );
            }
            return [];
        }

        $listKey = static::getListKey();
        $rows = $response->data[$listKey] ?? [];

        if (!is_array($rows) || empty($rows)) {
            return [];
        }

        $dtoClass = static::getDtoClass();
        $items = [];

        foreach ($rows as $row) {
            /** @var object $dto */
            $dto = $dtoClass::fromArray($row);
            $items[] = static::newInstance($dto, $client);
        }

        return $items;
    }

    // -----------------------------
    // Utilities
    // -----------------------------

    /** Ex.: Bookings -> "bookings" */
    protected static function getListKey(): string
    {
        return static::getResourcePath();
    }

    /**
     * @phpstan-return array<string,mixed>
     */
    protected function safeGetLinkedEntity(string $url, bool $throwOnError = false): array
    {
        if ($url === '') {
            return [];
        }

        $response = $this->client->get($url);
        if (!$response->isSuccessful() || !is_array($response->data)) {
            if ($throwOnError) {
                throw new ApiException('Failed to read a linked Cliniko resource.', self::buildResponseErrorContext($response));
            }
            return [];
        }

        return $response->data;
    }

    /**
     * @return array<string,mixed>
     */
    private static function buildResponseErrorContext($response): array
    {
        return [
            'error' => $response->error,
            'status_code' => $response->statusCode,
            'response_data' => $response->data,
            'raw_body' => $response->rawBody,
        ];
    }
}
