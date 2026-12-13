<?php

// Runs against the temporary stores in community-interactions.php only.
use Symfony\Component\HttpFoundation\Request;

$originalComments = $community->read()['comments'];
$fixture = [];
for ($index = 1; $index <= 75; $index++) {
    $fixture[] = [
        'id' => str_pad(dechex($index), 32, '0', STR_PAD_LEFT), 'guide' => 'community-erfahrungen',
        'kind' => 'comment', 'status' => 'approved', 'userId' => $owner, 'name' => 'test0',
        'email' => 'test0@example.invalid', 'topic' => 'Beitrag ' . $index, 'body' => 'Ein isolierter Testbeitrag.',
        'createdAt' => '2026-01-01T12:00:00+00:00', 'imageFile' => null,
    ];
}
$seed = static function () use ($community, $fixture): void {
    $community->update(static function (array &$data) use ($fixture): void { $data['comments'] = $fixture; });
};
$pageRequest = static fn (array $query = []): Request => Request::create('/api/community/activity', 'GET', $query);
$as(null);
try {
    $seed();
    $gap = static fn (array $body): Request => Request::create('/api/search-gap', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body));
    $status($controller->reportSearchGap($gap(['topic' => 'akku', 'text' => 'private'])), 400, 'No free text');
    $status($controller->reportSearchGap($gap(['topic' => 'unknown'])), 400, 'Fixed topics only');
    $status($controller->reportSearchGap($gap(['topic' => 'akku'])), 200, 'Count anonymous topic');
    $assert($community->read()['searchGaps'] === ['akku' => 1], 'Only aggregate persisted');
    $community->update(static function (array &$data): void {
        foreach ($data['comments'] as $i => &$comment) {
            $comment['section'] = $i % 2 === 0 ? 'suche' : 'biete';
        }
    });
    $offers = $json($controller->communityActivity($pageRequest(['thema' => 'biete'])));
    $assert($offers['totalCount'] === 37 && array_unique(array_column($offers['activities'], 'postTopic')) === ['biete'], 'Filter before pagination');
    $assert($json($controller->communityActivity($pageRequest(['thema' => 'geloest'])))['totalCount'] === 0, 'No false solutions');
    $status($controller->communityActivity($pageRequest(['thema' => 'bad'])), 400, 'Unknown filter rejected');
    $community->update(static function (array &$data) use ($fixture): void {
        $data['comments'][0]['guide'] = 'hilfe-anfragen';
        $data['comments'][0]['kind'] = 'repair_request';
        $data['comments'][1]['guide'] = 'hilfe-anfragen';
        $data['comments'][1]['kind'] = 'repair_answer';
        $data['comments'][1]['parentId'] = $fixture[0]['id'];
    });
    $as($owner);
    $status($controller->chooseRepairSolution($fixture[0]['id'], $request('POST', ['answerId' => $fixture[1]['id']])), 200, 'Owner selects approved answer');
    $as(null);
    $solved = $json($controller->communityActivity($pageRequest(['thema' => 'geloest'])));
    $assert(array_column($solved['activities'], 'id') === [$fixture[1]['id']], 'Solved feed selects only the winning answer');
    $assert(!isset($solved['searchGaps']), 'Topic counts stay out of public feed');
    $as($owner);
    foreach (['suche', 'biete', 'region'] as $i => $kind) {
        $submission = Request::create('/api/comments', 'POST', [
            'guide' => 'community-erfahrungen', 'kind' => 'comment', 'section' => $kind,
            'body' => 'Nur ein lokaler Testbeitrag.',
        ], [], [], ['HTTP_X_CSRF_TOKEN' => 'test-csrf', 'REMOTE_ADDR' => '192.0.2.' . (100 + $i)]);
        $status($controller->createComment($submission), 201, 'Member submits ' . $kind);
        $filtered = $json($controller->communityActivity($pageRequest(['thema' => $kind])));
        $assert($filtered['activities'][0]['postTopic'] === $kind, 'New post visible in ' . $kind);
    }
    $as(null);
    $seed();
    $first = $json($controller->communityActivity($pageRequest()));
    $assert(count($first['activities']) === 10 && $first['totalCount'] === 75, 'First page is exactly 10 of 75 posts');
    $assert($first['hasMore'] && is_string($first['nextCursor']), 'First page returns next cursor');
    $allIds = [];
    $cursor = null;
    $sizes = [];
    do {
        $page = $json($controller->communityActivity($pageRequest($cursor === null ? [] : ['cursor' => $cursor])));
        $sizes[] = count($page['activities']);
        $allIds = [...$allIds, ...array_column($page['activities'], 'id')];
        $cursor = $page['nextCursor'];
        $assert(count($sizes) <= 8, 'Cursor always advances');
    } while ($cursor !== null);
    $assert($sizes === [10, 10, 10, 10, 10, 10, 10, 5], 'All pages have 10 posts except the last');
    $assert(count($allIds) === 75 && count(array_unique($allIds)) === 75, 'No omissions or duplicates beyond the previous 60-post cap');
    $assert($allIds === array_reverse(array_column($fixture, 'id')), 'Equal timestamps are ordered deterministically by ID');
    $assert($page['hasMore'] === false && $page['nextCursor'] === null, 'Last page stops infinite scrolling');
    $focused = $json($controller->communityActivity($pageRequest(['post' => $fixture[0]['id']])));
    $assert(count($focused['activities']) === 10 && $focused['focusedActivity']['id'] === $fixture[0]['id'], 'Old notification target is separate from the 10-post page');
    $assert($focused['nextCursor'] === $first['nextCursor'], 'Focused post does not corrupt pagination boundary');
    $inPage = $json($controller->communityActivity($pageRequest(['post' => $fixture[74]['id']])));
    $assert($inPage['focusedActivity'] === null, 'In-page notification target is not duplicated');
    $missing = $json($controller->communityActivity($pageRequest(['post' => str_repeat('f', 32)])));
    $assert($missing['focusedActivity'] === null, 'Missing focus target is not exposed');
    $status($controller->communityActivity($pageRequest(['cursor' => 'invalid'])), 400, 'Invalid cursor is rejected');
    $status($controller->communityActivity($pageRequest(['cursor' => base64_encode('[1,"bad-id"]')])), 400, 'Malformed cursor payload is rejected');
    $status($controller->communityActivity($pageRequest(['sort' => 'unknown'])), 400, 'Invalid feed sort is rejected');

    $seed();
    $community->update(static function (array &$data) use ($fixture, $owner): void {
        $data['comments'][0]['communityLikes'] = [$owner];
        $data['comments'][1]['communityLikes'] = [$owner, 'second-user', 'third-user'];
        $data['comments'][2]['communityLikes'] = [$owner, 'second-user'];
        foreach (range(1, 2) as $index) {
            $data['comments'][] = [
                'id' => str_pad(dechex(900 + $index), 32, '0', STR_PAD_LEFT), 'guide' => 'community-erfahrungen',
                'kind' => 'community_reply', 'status' => 'approved', 'userId' => $owner, 'name' => 'test0',
                'email' => 'test0@example.invalid', 'body' => 'Eine Diskussion zum Beitrag.', 'parentId' => $fixture[3]['id'],
                'createdAt' => '2026-01-01T12:00:00+00:00', 'imageFile' => null,
            ];
        }
        $data['comments'][] = [
            'id' => str_pad(dechex(903), 32, '0', STR_PAD_LEFT), 'guide' => 'community-erfahrungen',
            'kind' => 'community_reply', 'status' => 'approved', 'userId' => $owner, 'name' => 'test0',
            'email' => 'test0@example.invalid', 'body' => 'Noch eine Diskussion.', 'parentId' => $fixture[4]['id'],
            'createdAt' => '2026-01-01T12:00:00+00:00', 'imageFile' => null,
        ];
    });
    $liked = $json($controller->communityActivity($pageRequest(['sort' => 'liked'])));
    $assert($liked['sort'] === 'liked' && $liked['activities'][0]['id'] === $fixture[1]['id'] && $liked['activities'][0]['likeCount'] === 3, 'Liked sort ranks posts by likes');
    $discussed = $json($controller->communityActivity($pageRequest(['sort' => 'discussed'])));
    $assert($discussed['sort'] === 'discussed' && $discussed['activities'][0]['id'] === $fixture[3]['id'] && $discussed['activities'][0]['replyCount'] === 2, 'Discussed sort ranks posts by replies');

    $community->update(static function (array &$data) use ($fixture): void {
        // Remove the boundary row and an unseen row, then insert a newer post.
        $data['comments'] = array_values(array_filter($data['comments'], static fn (array $comment): bool => !in_array($comment['id'], [$fixture[65]['id'], $fixture[64]['id']], true)));
        $new = $fixture[0];
        $new['id'] = str_repeat('e', 32);
        $new['createdAt'] = '2026-01-02T12:00:00+00:00';
        $data['comments'][] = $new;
    });
    $cursor = $first['nextCursor'];
    $continuedIds = array_column($first['activities'], 'id');
    $pageCount = 0;
    do {
        $page = $json($controller->communityActivity($pageRequest(['cursor' => $cursor])));
        $continuedIds = [...$continuedIds, ...array_column($page['activities'], 'id')];
        $cursor = $page['nextCursor'];
        $assert(++$pageCount <= 7, 'Changed feed cursor terminates');
    } while ($cursor !== null);
    $expected = array_values(array_filter(array_reverse(array_column($fixture, 'id')), static fn (string $id): bool => $id !== $fixture[64]['id']));
    $assert($continuedIds === $expected, 'Insertions/deletions do not shift the cursor or duplicate/skip surviving posts');

    $seed();
    $community->update(static function (array &$data): void { $data['comments'][0]['status'] = 'pending'; });
    $hidden = $json($controller->communityActivity($pageRequest(['post' => $fixture[0]['id']])));
    $assert($hidden['totalCount'] === 74 && $hidden['focusedActivity'] === null, 'Pending posts remain private when focused or paginated');
    $empty = $json($controller->communityActivity($pageRequest(['model' => 'Wildfire'])));
    $assert($empty['activities'] === [] && $empty['nextCursor'] === null && !$empty['hasMore'], 'An empty filtered feed has no next page');
} finally {
    $community->update(static function (array &$data) use ($originalComments): void { $data['comments'] = $originalComments; });
}
