<?php

declare(strict_types=1);

/*
 * Sends usage events for some tenants, keeps books of its own, and prints them at the end.
 *
 *   php load.php --seconds=30 --month=2027-01 [--strict] <url>[,<url>...] <key>...
 *
 * A request without a clear answer is sent again until it is accepted, and one of ten accepted requests is
 * sent once more. With --strict the first request that is not accepted at once is an error.
 */

const CLIENTS = 8;
const PAUSE = 0.05; // seconds between two requests of one client

$options = getopt('', ['seconds:', 'month:', 'strict'], $rest);
[$urls, $keys] = [explode(',', $argv[$rest]), array_slice($argv, $rest + 1)];
$strict = isset($options['strict']);
$end = microtime(true) + (float) $options['seconds'];
$run = bin2hex(random_bytes(4));
$from = strtotime($options['month'].'-01 00:00:00 UTC');
$to = min(strtotime('+1 month', $from) - 1, time());

$books = array_fill(0, count($keys), ['events' => 0, 'units' => 0]);
$requests = $again = $next = 0;
$slowest = 0.0;

$newBatch = static function () use (&$next, $keys, $from, $to, $run): array {
    $batch = ['tenant' => array_rand($keys), 'units' => 0, 'events' => [], 'booked' => false];
    for ($i = random_int(1, 50); $i > 0; --$i) {
        $quantity = random_int(1, 1000);
        $batch['units'] += $quantity;
        $batch['events'][] = [
            'event_id' => $run.'-'.++$next,
            'occurred_at' => gmdate('Y-m-d\TH:i:s\Z', random_int($from, $to)),
            'quantity' => $quantity,
        ];
    }

    return $batch;
};

$multi = curl_multi_init();
$running = []; // by client: the batch and its curl handle
$waiting = array_fill(0, CLIENTS, ['at' => 0.0, 'batch' => null]);
while (true) {
    $now = microtime(true);
    if ($now > $end + 120) {
        fwrite(\STDERR, "Some requests were not accepted within 2 minutes.\n");
        exit(1);
    }
    foreach ($waiting as $client => ['at' => $at, 'batch' => $batch]) {
        if ($now < $at) {
            continue;
        }
        if (null === $batch) {
            if ($now > $end) {
                unset($waiting[$client]);
                continue;
            }
            $batch = $newBatch();
        }
        $handle = curl_init($urls[array_rand($urls)].'/usage-events');
        curl_setopt_array($handle, [
            \CURLOPT_POSTFIELDS => json_encode(['events' => $batch['events']], \JSON_THROW_ON_ERROR),
            \CURLOPT_HTTPHEADER => ['Authorization: Bearer '.$keys[$batch['tenant']], 'Content-Type: application/json'],
            \CURLOPT_RETURNTRANSFER => true,
            \CURLOPT_TIMEOUT => 15,
        ]);
        curl_multi_add_handle($multi, $handle);
        $running[$client] = [$batch, $handle];
        unset($waiting[$client]);
    }
    if ([] === $running && [] === $waiting) {
        break;
    }

    curl_multi_exec($multi, $active);
    curl_multi_select($multi, 0.02);
    while (false !== $done = curl_multi_info_read($multi)) {
        $client = array_find_key($running, static fn (array $entry): bool => $entry[1] === $done['handle']);
        [$batch, $handle] = $running[$client];
        unset($running[$client]);
        $status = curl_getinfo($handle, \CURLINFO_RESPONSE_CODE);
        $slowest = max($slowest, curl_getinfo($handle, \CURLINFO_TOTAL_TIME));
        ++$requests;
        $pause = PAUSE;
        if (202 === $status) {
            if (!$batch['booked']) {
                $books[$batch['tenant']]['events'] += count($batch['events']);
                $books[$batch['tenant']]['units'] += $batch['units'];
            }
            $batch = !$batch['booked'] && 1 === random_int(1, 10) ? ['booked' => true] + $batch : null;
        } elseif ($strict || !in_array($status, [0, 503], true)) {
            // 0 is no answer. Any other status than 503 is wrong, also when parts of the system are down.
            fwrite(\STDERR, sprintf("A request was answered with %d: %s%s\n", $status, curl_multi_getcontent($handle), curl_error($handle)));
            exit(1);
        } else {
            ++$again;
            $pause = 0.3;
        }
        curl_multi_remove_handle($multi, $handle);
        $waiting[$client] = ['at' => microtime(true) + $pause, 'batch' => $batch];
    }
}

foreach ($books as $tenant => $book) {
    printf("tenant %d %d %d\n", $tenant, $book['events'], $book['units']);
}
printf("total %d requests, %d sent again, slowest %d ms\n", $requests, $again, 1000 * $slowest);
