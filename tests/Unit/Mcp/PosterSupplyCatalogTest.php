<?php

declare(strict_types=1);

namespace Tests\Unit\Mcp;

use App\Mcp\Http\McpController;
use App\Mcp\Services\McpServer;
use App\Mcp\Services\TokenAuthenticator;
use App\Mcp\Services\ToolRegistry;
use App\Mcp\Tools\PaydayTools;
use App\Payday3\Services\PosterSupplyCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Unit\Payday3\Fakes\ScriptedPoster;

require_once __DIR__ . '/Fakes.php';

final class PosterSupplyCatalogTest extends TestCase
{
    public static function directories(): iterable
    {
        yield 'supplier' => ['suppliers', 'storage.getSuppliers',
            ['supplier_id' => '9', 'supplier_name' => 'Synthetic supplier', 'supplier_phone' => 'redacted'],
            ['id' => 9, 'name' => 'Synthetic supplier']];
        yield 'ingredient' => ['ingredients', 'menu.getIngredients',
            ['ingredient_id' => '9', 'ingredient_name' => 'Synthetic cup', 'ingredient_unit' => 'p', 'ingredient_left' => 324],
            ['id' => 9, 'name' => 'Synthetic cup', 'unit' => 'p']];
        yield 'storage' => ['storages', 'storage.getStorages',
            ['storage_id' => '9', 'storage_name' => 'Synthetic store', 'storage_adress' => 'redacted'],
            ['id' => 9, 'name' => 'Synthetic store']];
        yield 'pack' => ['packs', 'storage.getPacks', ['pack_id' => '9', 'name' => 'Synthetic pack', 'unit' => 'p',
            'count' => '24.500', 'type' => '1'],
            ['id' => 9, 'name' => 'Synthetic pack', 'unit' => 'p', 'quantity' => '24.500', 'type' => 'custom']];
    }

    public function testUnnamedBasePackDoesNotHideTheRestOfTheDirectory(): void
    {
        $poster = new ScriptedPoster(['storage.getPacks' => [
            ['pack_id' => '1', 'name' => '', 'unit' => 'kg', 'count' => '0.0000', 'type' => '0'],
            ['pack_id' => '9', 'name' => 'Synthetic pack', 'unit' => 'kg', 'count' => '24.500', 'type' => '1'],
        ]]);
        $catalog = new PosterSupplyCatalog($poster);
        self::assertSame([
            ['id' => 1, 'name' => null, 'unit' => 'kg', 'quantity' => null, 'type' => 'base'],
            ['id' => 9, 'name' => 'Synthetic pack', 'unit' => 'kg', 'quantity' => '24.500', 'type' => 'custom'],
        ], $catalog->read('packs', '', 0, 100)['items']);
        self::assertSame([9], array_column($catalog->read('packs', 'synthetic', 0, 100)['items'], 'id'));
    }

    #[DataProvider('directories')]
    public function testOnlyKnownGetAndSafeDocumentedFields(string $kind, string $method, array $row, array $item): void
    {
        $poster = new ScriptedPoster([$method => [$row]]);
        self::assertSame(['kind' => $kind, 'items' => [$item], 'next_after_id' => null],
            (new PosterSupplyCatalog($poster))->read($kind, '', 0, 100));
        self::assertSame([['method' => $method, 'params' => [], 'http' => 'GET']], $poster->calls);
    }

    public function testSearchAndCursorExcludeInactiveEntries(): void
    {
        $poster = new ScriptedPoster(['menu.getIngredients' => [
            ['ingredient_id' => 6, 'ingredient_name' => 'Cups small', 'ingredient_unit' => 'p'],
            ['ingredient_id' => 2, 'ingredient_name' => 'Cups hidden', 'hidden' => 1],
            ['ingredient_id' => 3, 'ingredient_name' => 'Cups deleted', 'delete' => '1'],
            ['ingredient_id' => 4, 'ingredient_name' => 'Cups large', 'ingredient_unit' => 'unknown'],
            ['ingredient_id' => 5, 'ingredient_name' => 'Towels', 'ingredient_unit' => 'p'],
        ]]);
        $catalog = new PosterSupplyCatalog($poster);
        self::assertSame(['kind' => 'ingredients', 'items' => [['id' => 4, 'name' => 'Cups large', 'unit' => null]],
            'next_after_id' => 4], $catalog->read('ingredients', 'cups', 0, 1));
        self::assertSame(['kind' => 'ingredients', 'items' => [['id' => 6, 'name' => 'Cups small', 'unit' => 'p']],
            'next_after_id' => null], $catalog->read('ingredients', 'cups', 4, 1));
    }

    public function testProviderFailureIsNotAnEmptyDirectory(): void
    {
        $poster = new ScriptedPoster(['storage.getSuppliers' => ['success' => 0]]);
        $this->expectException(\UnexpectedValueException::class);
        (new PosterSupplyCatalog($poster))->read('suppliers', '', 0, 100);
    }

    public function testExactStorageReturnsTheSameFieldsAsTheDirectory(): void
    {
        $row = ['storage_id' => '9', 'storage_name' => ' Synthetic store ', 'storage_adress' => 'redacted'];
        $poster = new ScriptedPoster(['storage.getStorage' => $row, 'storage.getStorages' => [$row]]);
        $catalog = new PosterSupplyCatalog($poster);

        self::assertSame($catalog->read('storages', '', 0, 100)['items'][0], $catalog->storage(9));
        self::assertSame([['method' => 'storage.getStorage', 'params' => ['storage_id' => 9], 'http' => 'GET']],
            $poster->callsTo('storage.getStorage'));

        $poster->responses['storage.getStorage'] = $row + ['delete' => '1'];
        self::assertNull($catalog->storage(9));
        $this->expectException(\UnexpectedValueException::class);
        $catalog->storage(8);
    }

    public function testExactIngredientReturnsTheSameFieldsAsTheDirectory(): void
    {
        $row = ['ingredient_id' => '9', 'ingredient_name' => ' Synthetic cup ', 'ingredient_unit' => 'p',
            'ingredient_left' => 324, 'id_1c' => 'private'];
        $poster = new ScriptedPoster(['menu.getIngredient' => $row, 'menu.getIngredients' => [$row]]);
        $catalog = new PosterSupplyCatalog($poster);

        self::assertSame($catalog->read('ingredients', '', 0, 100)['items'][0], $catalog->ingredient(9));
        self::assertSame([['method' => 'menu.getIngredient', 'params' => ['ingredient_id' => 9], 'http' => 'GET']],
            $poster->callsTo('menu.getIngredient'));

        $poster->responses['menu.getIngredient'] = $row + ['hidden' => '1'];
        self::assertNull($catalog->ingredient(9));
        $poster->responses['menu.getIngredient'] = $row + ['delete' => '1'];
        self::assertNull($catalog->ingredient(9));
        $poster->responses['menu.getIngredient'] = ['response' => null];
        self::assertNull($catalog->ingredient(9));
        $poster->responses['menu.getIngredient'] = $row;
        $this->expectException(\UnexpectedValueException::class);
        $catalog->ingredient(8);
    }

    public function testExactPackUsesTheDirectoryProjectionAndRejectsAnotherPack(): void
    {
        $base = ['pack_id' => '1', 'name' => '', 'unit' => 'kg', 'count' => '0.0000', 'type' => '0'];
        $custom = ['pack_id' => '9', 'name' => ' Synthetic pack ', 'unit' => 'p',
            'count' => '24.500', 'type' => '1', 'private_metadata' => 'redacted'];
        $poster = new ScriptedPoster(['storage.getPack' => $base, 'storage.getPacks' => [$base, $custom]]);
        $catalog = new PosterSupplyCatalog($poster);
        $packs = $catalog->read('packs', '', 0, 100)['items'];

        self::assertSame($packs[0], $catalog->pack(1));
        self::assertSame([['method' => 'storage.getPack', 'params' => ['pack_id' => 1], 'http' => 'GET']],
            $poster->callsTo('storage.getPack'));
        $poster->responses['storage.getPack'] = $custom;
        self::assertSame($packs[1], $catalog->pack(9));
        $poster->responses['storage.getPack'] = $custom + ['delete' => '1'];
        self::assertNull($catalog->pack(9));
        foreach ([null, [], ['response' => null]] as $emptyResponse) {
            $poster->responses['storage.getPack'] = $emptyResponse;
            self::assertNull($catalog->pack(9));
        }
        $poster->responses['storage.getPack'] = $custom;
        $this->expectException(\UnexpectedValueException::class);
        $catalog->pack(4);
    }

    public function testMcpRechecksPaydayRightBeforePosterAndRejectsOtherMethods(): void
    {
        $poster = new ScriptedPoster([
            'storage.getSuppliers' => [['supplier_id' => 9, 'supplier_name' => 'Synthetic supplier']],
            'menu.getIngredient' => ['ingredient_id' => 9, 'ingredient_name' => 'Synthetic cup', 'ingredient_unit' => 'p'],
            'storage.getPack' => ['pack_id' => 9, 'name' => 'Synthetic pack', 'unit' => 'p', 'count' => '2', 'type' => 1],
        ]);
        $catalog = new PosterSupplyCatalog($poster);
        $tools = new PaydayTools(static fn (string $service) => $service === PosterSupplyCatalog::class
            ? $catalog : throw new \LogicException('Unexpected service lookup.'));
        $rights = '{"schedule":1}';
        $tokens = new FakeTokens();
        $tokens->permissionsOf = static function () use (&$rights): string { return $rights; };
        $token = $tokens->issue('staff@example.com', 'test laptop');
        $logger = new NullLogger();
        $controller = new McpController(new TokenAuthenticator($tokens),
            new McpServer(new ToolRegistry([$tools]), new FakeLog(), $logger), $logger, 'https://veranda.my');

        $call = static function (array $arguments, string $name = 'payday_supply_catalog') use ($controller, $token): array {
            $request = (new ServerRequestFactory())->createServerRequest('POST', '/mcp')
                ->withHeader('Authorization', 'Bearer ' . $token);
            $request->getBody()->write(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
                'params' => ['name' => $name, 'arguments' => $arguments]], JSON_THROW_ON_ERROR));
            $response = $controller->handle($request, new Response());
            self::assertSame(200, $response->getStatusCode());
            return json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        };

        self::assertSame(-32602, $call(['kind' => 'suppliers'])['error']['code']);
        self::assertSame(-32602, $call(['ingredient_id' => 9], 'payday_ingredient')['error']['code']);
        self::assertSame([], $poster->calls);
        self::assertSame(-32602, $call(['pack_id' => 9], 'payday_pack')['error']['code']);
        $rights = '{"payday":1}';
        self::assertTrue($call(['pack_id' => 0], 'payday_pack')['result']['isError']);
        self::assertTrue($call(['kind' => 'storage.deleteSupply'])['result']['isError']);
        self::assertTrue($call(['kind' => 'suppliers', 'limit' => 201])['result']['isError']);
        self::assertTrue($call(['ingredient_id' => 0], 'payday_ingredient')['result']['isError']);
        self::assertSame([], $poster->calls);
        self::assertFalse($call(['kind' => 'suppliers'])['result']['isError']);
        $ingredient = $call(['ingredient_id' => 9], 'payday_ingredient')['result'];
        self::assertFalse($ingredient['isError']);
        self::assertSame(['ingredient' => ['id' => 9, 'name' => 'Synthetic cup', 'unit' => 'p']],
            json_decode($ingredient['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR));
        $pack = $call(['pack_id' => 9], 'payday_pack')['result'];
        self::assertFalse($pack['isError']);
        self::assertSame(['pack' => ['id' => 9, 'name' => 'Synthetic pack', 'unit' => 'p', 'quantity' => '2',
            'type' => 'custom']], json_decode($pack['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR));
        $poster->responses['menu.getIngredient'] = static function (): never {
            throw new \RuntimeException('Synthetic private upstream error');
        };
        $failure = $call(['ingredient_id' => 9], 'payday_ingredient')['result'];
        self::assertTrue($failure['isError']);
        self::assertStringNotContainsString('Synthetic private upstream error', $failure['content'][0]['text']);
        $rights = '{"schedule":1}';
        self::assertSame(-32602, $call(['kind' => 'suppliers'])['error']['code']);
        self::assertSame(-32602, $call(['ingredient_id' => 9], 'payday_ingredient')['error']['code']);
        self::assertSame([['method' => 'storage.getSuppliers', 'params' => [], 'http' => 'GET']],
            $poster->callsTo('storage.getSuppliers'));
        self::assertCount(2, $poster->callsTo('menu.getIngredient'));
    }
}
