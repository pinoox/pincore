<?php

use Pinoox\Component\Database\Connections\MySqlConnection;
use Pinoox\Component\Database\Model;
use Pinoox\Portal\Database\DB;

it('compiles simple mysql delete using multi-table alias form compatible with MySQL 5.7+', function () {
    $pdo = new PDO('sqlite::memory:');
    $connection = new MySqlConnection($pdo, 'testdb', 'market_');

    $query = $connection->table('collections')
        ->where('collections.id', 7);

    $sql = $query->getGrammar()->compileDelete($query);

    expect($sql)->toBe('delete `collections` from `market_collections` as `collections` where `collections`.`id` = ?');
});

it('compiles mysql delete with order by and limit as single-table delete without alias', function () {
    $pdo = new PDO('sqlite::memory:');
    $connection = new MySqlConnection($pdo, 'testdb', 'market_');

    $query = $connection->table('collections')
        ->where('collections.status', 'expired')
        ->orderBy('collections.id')
        ->limit(10);

    $sql = $query->getGrammar()->compileDelete($query);

    expect($sql)->toBe('delete from `market_collections` where `market_collections`.`status` = ? order by `market_collections`.`id` asc limit 10')
        ->and($sql)->not->toContain(' as ');
});

it('resolves explicit $package property on Model outside App namespace', function () {
    $model = new class extends Model {
        protected ?string $package = 'com_test_declared_pkg';
        protected $table = 'widgets';
    };

    expect($model->declaredPackage())->toBe('com_test_declared_pkg')
        ->and(DB::packageNameForModel($model::class))->toBe('com_test_declared_pkg');
});
