<?php

use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Exceptions\Request\RequestException;
use Saloon\Exceptions\Request\Statuses\NotFoundException;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use TremulantTech\Veeqo\Data\ChannelSellables\CreateChannelSellableData;
use TremulantTech\Veeqo\Exceptions\Forbidden;
use TremulantTech\Veeqo\Exceptions\NotFound;
use TremulantTech\Veeqo\Exceptions\RateLimited;
use TremulantTech\Veeqo\Exceptions\ServerError;
use TremulantTech\Veeqo\Exceptions\Unauthorized;
use TremulantTech\Veeqo\Exceptions\UnexpectedResponse;
use TremulantTech\Veeqo\Exceptions\ValidationFailed;
use TremulantTech\Veeqo\Exceptions\VeeqoException;
use TremulantTech\Veeqo\Exceptions\VeeqoRequestException;
use TremulantTech\Veeqo\Requests\ChannelSellables\CreateChannelSellable;
use TremulantTech\Veeqo\Requests\Orders\GetOrder;
use TremulantTech\Veeqo\Requests\Orders\ListOrders;
use TremulantTech\Veeqo\Requests\Tags\ListTags;
use TremulantTech\Veeqo\Veeqo;

function caught(MockResponse $response): VeeqoRequestException
{
    try {
        veeqo(new MockClient([GetOrder::class => $response]))->send(new GetOrder(1));
    } catch (VeeqoRequestException $e) {
        return $e;
    }

    throw new LogicException('Expected a VeeqoRequestException');
}

it('throws an SDK exception per status', function (MockResponse $response, string $class) {
    $e = caught($response);

    expect($e)->toBeInstanceOf($class)
        ->toBeInstanceOf(VeeqoException::class)
        ->toBeInstanceOf(RequestException::class);
})->with([
    '400' => [fn () => fixtureResponse('responses/errors.400.orders.bad_page_size'), ValidationFailed::class],
    '422' => [fn () => MockResponse::make(['error_messages' => ['Sku is taken']], 422), ValidationFailed::class],
    '401' => [fn () => fixtureResponse('responses/errors.401'), Unauthorized::class],
    '403' => [fn () => fixtureResponse('responses/errors.403.suppliers.list'), Forbidden::class],
    '404' => [fn () => fixtureResponse('responses/errors.404.order'), NotFound::class],
    '429' => [fn () => fixtureResponse('responses/errors.429'), RateLimited::class],
    '500' => [fn () => MockResponse::make('', 500), ServerError::class],
    '503' => [fn () => MockResponse::make('<html>down</html>', 503), ServerError::class],
]);

it('throws the base exception for a status without a subclass', function () {
    expect(get_class(caught(MockResponse::make([], 409))))->toBe(VeeqoRequestException::class);
});

it('does not extend Saloon status exceptions', function () {
    expect(caught(fixtureResponse('responses/errors.404.order')))->not->toBeInstanceOf(NotFoundException::class);
});

it('flattens every Veeqo error body shape', function (MockResponse $response, array $messages) {
    expect(caught($response)->errorMessages())->toBe($messages);
})->with([
    'list' => [fn () => fixtureResponse('responses/errors.400.orders.bad_page_size'), ['Infinity']],
    'string' => [fn () => fixtureResponse('responses/errors.400.shipping.rates'), ['Order must have a destination address.']],
    'status/error, string status' => [fn () => fixtureResponse('responses/errors.404.product'), ['Not Found']],
    'status/error, int status' => [fn () => fixtureResponse('responses/errors.404.route'), ['Not Found']],
    '422 list' => [fn () => MockResponse::make(['error_messages' => ['Sku is taken', 'Title is blank']], 422), ['Sku is taken', 'Title is blank']],
    'rails full_messages' => [fn () => fixtureResponse('docs/errors.422.update-allocation-package'), ['Weight must be greater than or equal to 0']],
    'json-encoded upstream error stays a string' => [fn () => MockResponse::make(['error_messages' => ['{"code":"bad"}']], 422), ['{"code":"bad"}']],
    'empty 429' => [fn () => fixtureResponse('responses/errors.429'), []],
    'non-json 5xx' => [fn () => MockResponse::make('<html>down</html>', 503), []],
]);

it('leaves connection failures as Saloon fatal exceptions', function () {
    $mock = new MockClient([GetOrder::class => connectionFailure()]);

    expect(fn () => veeqo($mock)->send(new GetOrder(1)))->toThrow(FatalRequestException::class);
});

it('throws UnexpectedResponse when a 2xx body is not JSON', function (string $request, Closure $call) {
    $response = MockResponse::make('<html>Bad gateway</html>', 200, ['Content-Type' => 'text/html']);

    try {
        $call(veeqo(new MockClient([$request => $response])));
        $this->fail('Expected UnexpectedResponse');
    } catch (UnexpectedResponse $e) {
        expect($e->getResponse()->body())->toBe('<html>Bad gateway</html>')
            ->and($e->mismatches())->toBe(['body is not JSON: Syntax error']);
    }
})->with([
    'single entity' => [GetOrder::class, fn (Veeqo $veeqo) => $veeqo->orders()->get(1)],
    'list' => [ListTags::class, fn (Veeqo $veeqo) => $veeqo->tags()->list()],
    'paged list' => [ListOrders::class, fn (Veeqo $veeqo) => iterator_to_array($veeqo->orders()->list())],
    'JSON:API entity' => [CreateChannelSellable::class, fn (Veeqo $veeqo) => $veeqo->channelSellables()->create(new CreateChannelSellableData(sellableId: 1, channelId: 2, remoteId: 'B0'))],
]);
