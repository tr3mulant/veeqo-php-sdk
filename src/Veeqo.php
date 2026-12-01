<?php

namespace TremulantTech\Veeqo;

use CuyZ\Valinor\Mapper\MappingError;
use CuyZ\Valinor\Mapper\TreeMapper;
use CuyZ\Valinor\MapperBuilder;
use CuyZ\Valinor\Normalizer\Format;
use CuyZ\Valinor\Normalizer\Normalizer;
use CuyZ\Valinor\NormalizerBuilder;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Generator;
use JsonException;
use LogicException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;
use Saloon\Contracts\Authenticator;
use Saloon\Enums\Method;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Exceptions\Request\RequestException;
use Saloon\Http\Auth\HeaderAuthenticator;
use Saloon\Http\Auth\TokenAuthenticator;
use Saloon\Http\Connector;
use Saloon\Http\PendingRequest;
use Saloon\Http\Request;
use Saloon\Http\Response;
use Saloon\PaginationPlugin\Contracts\HasPagination;
use Saloon\PaginationPlugin\PagedPaginator;
use Saloon\RateLimitPlugin\Contracts\RateLimitStore;
use Saloon\RateLimitPlugin\Limit;
use Saloon\RateLimitPlugin\Traits\HasRateLimits;
use Saloon\Traits\Plugins\AcceptsJson;
use Saloon\Traits\Plugins\AlwaysThrowOnErrors;
use Throwable;
use TremulantTech\Veeqo\Exceptions\UnexpectedResponse;
use TremulantTech\Veeqo\Exceptions\VeeqoRequestException;
use TremulantTech\Veeqo\Resources\AllocationPackages;
use TremulantTech\Veeqo\Resources\Allocations;
use TremulantTech\Veeqo\Resources\BulkTagging;
use TremulantTech\Veeqo\Resources\Channels;
use TremulantTech\Veeqo\Resources\ChannelSellables;
use TremulantTech\Veeqo\Resources\CurrentCompany;
use TremulantTech\Veeqo\Resources\Customers;
use TremulantTech\Veeqo\Resources\DeliveryMethods;
use TremulantTech\Veeqo\Resources\KitContents;
use TremulantTech\Veeqo\Resources\Kits;
use TremulantTech\Veeqo\Resources\Labels;
use TremulantTech\Veeqo\Resources\LineItems;
use TremulantTech\Veeqo\Resources\Notes;
use TremulantTech\Veeqo\Resources\Orders;
use TremulantTech\Veeqo\Resources\Payments;
use TremulantTech\Veeqo\Resources\ProductProperties;
use TremulantTech\Veeqo\Resources\ProductPropertySpecifics;
use TremulantTech\Veeqo\Resources\Products;
use TremulantTech\Veeqo\Resources\PurchaseOrderProductVariants;
use TremulantTech\Veeqo\Resources\PurchaseOrders;
use TremulantTech\Veeqo\Resources\Rates;
use TremulantTech\Veeqo\Resources\Returns;
use TremulantTech\Veeqo\Resources\Shipments;
use TremulantTech\Veeqo\Resources\Shipping;
use TremulantTech\Veeqo\Resources\StockEntries;
use TremulantTech\Veeqo\Resources\Suppliers;
use TremulantTech\Veeqo\Resources\Tags;
use TremulantTech\Veeqo\Resources\TrackingEvents;
use TremulantTech\Veeqo\Resources\Warehouses;

class Veeqo extends Connector implements HasPagination
{
    use AcceptsJson;
    use AlwaysThrowOnErrors;
    use HasRateLimits;

    /**
     * 1 request + 3 retries, backing off 1s, 2s, 4s; callers tune these per connector or request (ADR 0001).
     */
    public ?int $tries = 4;

    public ?int $retryInterval = 1000;

    public ?bool $useExponentialBackoff = true;

    private readonly string $limiterPrefix;

    private ?TreeMapper $mapper = null;

    /** @var Normalizer<array<mixed>|scalar|null>|null */
    private static ?Normalizer $normalizer = null;

    /**
     * Private so a connector is only built by credential kind, one per Veeqo account (ADR 0005).
     */
    final private function __construct(
        private readonly Authenticator $credential,
        #[\SensitiveParameter] string $secret,
        ?RateLimitStore $rateLimitStore,
    ) {
        $this->limiterPrefix = 'veeqo:'.hash('sha256', $secret);
        $this->rateLimitStore = $rateLimitStore;
        $this->rateLimitingEnabled = $rateLimitStore !== null;
        $this->detectTooManyAttempts = false;
    }

    public static function withApiKey(#[\SensitiveParameter] string $apiKey, ?RateLimitStore $rateLimitStore = null): static
    {
        return new static(new HeaderAuthenticator($apiKey, 'x-api-key'), $apiKey, $rateLimitStore);
    }

    public static function withAccessToken(#[\SensitiveParameter] string $accessToken, ?RateLimitStore $rateLimitStore = null): static
    {
        return new static(new TokenAuthenticator($accessToken), $accessToken, $rateLimitStore);
    }

    public function allocationPackages(): AllocationPackages
    {
        return new AllocationPackages($this);
    }

    public function allocations(): Allocations
    {
        return new Allocations($this);
    }

    public function bulkTagging(): BulkTagging
    {
        return new BulkTagging($this);
    }

    public function channels(): Channels
    {
        return new Channels($this);
    }

    public function channelSellables(): ChannelSellables
    {
        return new ChannelSellables($this);
    }

    public function currentCompany(): CurrentCompany
    {
        return new CurrentCompany($this);
    }

    public function customers(): Customers
    {
        return new Customers($this);
    }

    public function deliveryMethods(): DeliveryMethods
    {
        return new DeliveryMethods($this);
    }

    public function kitContents(): KitContents
    {
        return new KitContents($this);
    }

    public function kits(): Kits
    {
        return new Kits($this);
    }

    public function labels(): Labels
    {
        return new Labels($this);
    }

    public function lineItems(): LineItems
    {
        return new LineItems($this);
    }

    public function notes(): Notes
    {
        return new Notes($this);
    }

    public function orders(): Orders
    {
        return new Orders($this);
    }

    public function payments(): Payments
    {
        return new Payments($this);
    }

    public function productProperties(): ProductProperties
    {
        return new ProductProperties($this);
    }

    public function productPropertySpecifics(): ProductPropertySpecifics
    {
        return new ProductPropertySpecifics($this);
    }

    public function products(): Products
    {
        return new Products($this);
    }

    public function purchaseOrderProductVariants(): PurchaseOrderProductVariants
    {
        return new PurchaseOrderProductVariants($this);
    }

    public function purchaseOrders(): PurchaseOrders
    {
        return new PurchaseOrders($this);
    }

    public function rates(): Rates
    {
        return new Rates($this);
    }

    public function returns(): Returns
    {
        return new Returns($this);
    }

    public function shipments(): Shipments
    {
        return new Shipments($this);
    }

    public function shipping(): Shipping
    {
        return new Shipping($this);
    }

    public function stockEntries(): StockEntries
    {
        return new StockEntries($this);
    }

    public function suppliers(): Suppliers
    {
        return new Suppliers($this);
    }

    public function tags(): Tags
    {
        return new Tags($this);
    }

    public function trackingEvents(): TrackingEvents
    {
        return new TrackingEvents($this);
    }

    public function warehouses(): Warehouses
    {
        return new Warehouses($this);
    }

    public function resolveBaseUrl(): string
    {
        return 'https://api.veeqo.com';
    }

    protected function defaultAuth(): Authenticator
    {
        return $this->credential;
    }

    /**
     * A fixed window can pass 2N across a boundary: 25 per 5s caps a burst at 50, under the ~56 observed (ADR 0009).
     */
    protected function resolveLimits(): array
    {
        return [Limit::allow(25)->everySeconds(5)->sleep()];
    }

    protected function getLimiterPrefix(): string
    {
        return $this->limiterPrefix;
    }

    /**
     * Only reached via the plugin's useRateLimitPlugin(): a store is only ever passed at construction (ADR 0009).
     */
    protected function resolveRateLimitStore(): RateLimitStore
    {
        throw new LogicException('Pass rateLimitStore: to Veeqo::withApiKey() or Veeqo::withAccessToken() to enable rate limiting.');
    }

    /**
     * PHP sends a list as key%5B0%5D=; Veeqo reads only the bracket form key%5B%5D=, on every endpoint.
     */
    public function handlePsrRequest(RequestInterface $request, PendingRequest $pendingRequest): RequestInterface
    {
        $uri = $request->getUri();

        return $request->withUri($uri->withQuery((string) preg_replace('/%5B\d+%5D=/', '%5B%5D=', $uri->getQuery())));
    }

    public function getRequestException(Response $response, ?Throwable $senderException): VeeqoRequestException
    {
        return VeeqoRequestException::fromResponse($response, $senderException);
    }

    /**
     * A 429 was refused outright, so any method can be resent. A 5xx or connection failure on a write
     * may already have taken effect, so only GET retries those (ADR 0001).
     */
    public function handleRetry(FatalRequestException|RequestException $exception, Request $request): bool
    {
        if ($exception instanceof RequestException && $exception->getResponse()->status() === 429) {
            return true;
        }

        return $request->getMethod() === Method::GET
            && ($exception instanceof FatalRequestException || $exception->getResponse()->serverError());
    }

    public function paginate(Request $request): PagedPaginator
    {
        return new class(connector: $this, request: $request) extends PagedPaginator
        {
            protected ?int $perPageLimit = 100;

            protected function applyPagination(Request $request): Request
            {
                $request->query()->merge(['page' => $this->page, 'page_size' => $this->perPageLimit]);

                return $request;
            }

            /**
             * Veeqo list endpoints return a bare JSON array, so a short page means the end.
             */
            protected function isLastPage(Response $response): bool
            {
                return count(Veeqo::decode($response)) < $this->perPageLimit;
            }

            protected function getPageItems(Response $response, Request $request): array
            {
                return Veeqo::decode($response);
            }
        };
    }

    /**
     * @internal
     *
     * The body of a download, which only a 200 carries: any other 2xx (a 302 is never followed) throws.
     *
     * @throws UnexpectedResponse
     */
    public function download(Request $request): StreamInterface
    {
        $response = $this->send($request);
        if ($response->status() !== 200) {
            throw new UnexpectedResponse($response, ["Expected a 200 download, got {$response->status()}"]);
        }

        return $response->stream();
    }

    /**
     * @internal
     *
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return T
     *
     * @throws UnexpectedResponse
     */
    public function hydrate(string $class, Response $response): object
    {
        return $this->map($class, self::decode($response), $response);
    }

    /**
     * @internal
     *
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return list<T>
     *
     * @throws UnexpectedResponse
     */
    public function hydrateList(string $class, Response $response): array
    {
        $items = self::decode($response);

        if (! array_is_list($items)) {
            throw new UnexpectedResponse($response, ['Expected a JSON array']);
        }

        return array_map(fn (mixed $item) => $this->map($class, $item, $response), $items);
    }

    /**
     * @internal
     *
     * Every item across every page, lazily. Yields one by one: `yield from` across pages repeats keys.
     *
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return Generator<int, T>
     *
     * @throws UnexpectedResponse
     */
    public function hydratePages(string $class, Request $request): Generator
    {
        foreach ($this->paginate($request) as $page) {
            if (! $page instanceof Response) {
                throw new LogicException('Expected a synchronous page');
            }
            foreach ($this->hydrateList($class, $page) as $item) {
                yield $item;
            }
        }
    }

    /**
     * @internal
     *
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return T
     *
     * @throws UnexpectedResponse
     */
    public function hydrateJsonApi(string $class, Response $response): object
    {
        return $this->map($class, self::unwrapJsonApi(self::decode($response)), $response);
    }

    /**
     * @internal
     *
     * A JSON:API `data` object as the flat entity: its numeric string id as an int, beside its attributes (ADR 0006).
     *
     * @pure
     */
    public static function unwrapJsonApi(mixed $body): mixed
    {
        if (! is_array($body) || ! is_array($body['data'] ?? null) || ! is_array($body['data']['attributes'] ?? null)) {
            return $body;
        }
        $id = $body['data']['id'] ?? null;

        return ['id' => is_numeric($id) ? (int) $id : $id, ...$body['data']['attributes']];
    }

    /**
     * @internal
     *
     * @pure
     */
    public static function propertyName(string $wireKey): string
    {
        return lcfirst(str_replace('_', '', ucwords(rtrim($wireKey, '?'), '_')));
    }

    /**
     * @internal
     *
     * A date filter as DATE_ATOM in UTC, because Veeqo's *[before] filters include the whole UTC day of the date sent.
     */
    public static function queryDate(?DateTimeInterface $date): ?string
    {
        return $date === null ? null : DateTimeImmutable::createFromInterface($date)->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM);
    }

    /**
     * @internal
     *
     * A request body in wire terms: null properties dropped, snake_case keys, DATE_ATOM dates, enum values (ADR 0010).
     *
     * @return array<string, mixed>
     */
    public static function normalize(object $data): array
    {
        self::$normalizer ??= (new NormalizerBuilder)
            ->registerTransformer(self::toWire(...))
            ->normalizer(Format::array());

        $body = self::$normalizer->normalize($data);
        if (! is_array($body)) {
            throw new LogicException('Expected an object to normalize to an array');
        }

        /** @var array<string, mixed> $body */
        return $body;
    }

    /**
     * @pure
     *
     * @param  pure-callable(): mixed  $next
     */
    private static function toWire(object $value, callable $next): mixed
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format(DATE_ATOM);
        }
        $normalized = $next();
        if (! is_array($normalized)) {
            return $normalized;
        }
        $body = [];
        foreach ($normalized as $key => $field) {
            if ($field !== null) {
                // A digit ending a later word is its own segment (`addressLine1` → `address_line_1`), one ending the first word isn't (`address1`), as in Veeqo's request keys.
                $body[strtolower((string) preg_replace(['/([A-Z][a-z]*)(\d)/', '/[A-Z]/'], ['$1_$2', '_$0'], (string) $key))] = $field;
            }
        }

        return $body;
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return T
     */
    private function map(string $class, mixed $source, Response $response): object
    {
        try {
            return $this->mapper()->map($class, $source);
        } catch (MappingError $error) {
            throw UnexpectedResponse::fromMappingError($response, $error);
        }
    }

    /**
     * @internal
     *
     * Saloon decodes with JSON_THROW_ON_ERROR, so a non-JSON 2xx (a gateway's HTML page) would escape as JsonException (ADR 0001).
     *
     * @return array<array-key, mixed> As Saloon types json(), which is natively mixed.
     *
     * @throws UnexpectedResponse
     */
    public static function decode(Response $response): mixed
    {
        try {
            return $response->json();
        } catch (JsonException $error) {
            throw new UnexpectedResponse($response, ["body is not JSON: {$error->getMessage()}"]);
        }
    }

    private function mapper(): TreeMapper
    {
        return $this->mapper ??= (new MapperBuilder)
            ->allowSuperfluousKeys()
            ->registerKeyConverter(self::propertyName(...))
            ->registerConverter(self::money(...))
            ->mapper();
    }

    /**
     * var_export, because (string) cuts a float to 14 digits (ADR 0007).
     *
     * @pure
     *
     * @return numeric-string
     */
    private static function money(int|float $money): string
    {
        return var_export($money, true); // @phpstan-ignore return.type (a JSON number is finite, so this is always digits)
    }
}
