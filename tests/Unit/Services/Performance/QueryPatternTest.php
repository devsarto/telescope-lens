<?php

use DevSarto\TelescopeLens\Services\Performance\QueryPattern;

it('keeps no value of a statement, bound or written into the SQL', function (string $sql, string $pattern) {
    expect(QueryPattern::of($sql))->toBe($pattern);
})->with([
    'bound values'           => ['select * from "users" where "id" = ? limit 1', 'select * from "users" where "id" = ? limit ?'],
    'a quoted string'        => ["select * from users where email = 'ana@example.com'", 'select * from users where email = ?'],
    'an escaped quote'       => ["select * from users where name = 'O''Brien' and note = 'it\\'s'", 'select * from users where name = ? and note = ?'],
    'numbers'                => ['select * from orders where id = 42 and total > 19.99', 'select * from orders where id = ? and total > ?'],
    'digits of a name'       => ['select t1.id from users2 as t1 where "h0" = $1', 'select t1.id from users2 as t1 where "h0" = $1'],
    'a list of any length'   => ['select * from users where id in (1, 2, 3)', 'select * from users where id in (?…)'],
    'bound lists'            => ['select * from users where id in (?, ?)', 'select * from users where id in (?…)'],
    'rows of an insert'      => ['insert into logs (a, b) values (?, ?), (?, ?), (?, ?)', 'insert into logs (a, b) values (?…), …'],
    'one-column rows'        => ['insert into logs (a) values (?), (?)', 'insert into logs (a) values (?), …'],
    'whitespace'             => ["select *\n   from users\twhere id = ?", 'select * from users where id = ?'],
]);

it('gives statements that differ only in a value, or in how many rows they insert, one pattern', function () {
    expect(QueryPattern::of("select * from users where email = 'a@b.c'"))->toBe(QueryPattern::of("select * from users where email = 'x@y.z'"))
        ->and(QueryPattern::of('insert into t (a, b) values (?, ?)'))->not->toBe(QueryPattern::of('insert into t (a, b) values (?, ?), (?, ?)'))
        ->and(QueryPattern::of('insert into t (a, b) values (?, ?), (?, ?)'))->toBe(QueryPattern::of('insert into t (a, b) values (?, ?), (?, ?), (?, ?), (?, ?)'));
});

it('cuts a pattern to what the column holds', function () {
    expect(mb_strlen(QueryPattern::of('select ' . str_repeat('a_column, ', 400) . 'x from t')))->toBe(QueryPattern::MAX_LENGTH);
});
