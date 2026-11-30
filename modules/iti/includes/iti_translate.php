<?php
/**
 * iti_translate.php — fill a programme's missing texts in one language by translating them with Claude.
 *
 * Covers: programme title / subtitle / intro, day titles and narratives, activity notes, day transfers,
 * included / not included, and the descriptions of the programme's lodges and destinations (iti_texts.php).
 * Only EMPTY target fields are written — edited translations are never overwritten.
 *
 * Automatic since 30 Nov 2026: a programme made in a language its sample does not have (most samples have no
 * Spanish / German) came out in English with Italian pieces. iti_translate_fill() runs when a programme is
 * generated from the Calc (iti_final_generate()), created from a sample (iti_ps_create_personal()) or its language is
 * changed in the editor. Every call goes through iti_ai_call() (action "translate": Hub limits, cost in iti_ai_usage).
 */

require_once __DIR__ . '/iti_texts.php';
require_once __DIR__ . '/iti_ai_service.php';

const ITI_TR_MODEL = 'claude-sonnet-5-5';
const ITI_TR_BATCH_CHARS = 8000;   // characters of source text per call: well inside max_tokens, and a fast answer

/** One call: [key => text] in $from → [key => text] in $to. $ctx goes to iti_ai_call(). */
function iti_tr_call(array $items, string $from, string $to, array $ctx = []): array {
    $names = ['it' => 'Italian', 'en' => 'English', 'fr' => 'French', 'es' => 'Spanish', 'de' => 'German'];
    $list = [];
    foreach ($items as $id => $text) $list[] = ['id' => (string)$id, 'text' => (string)$text];

    $system = 'You translate safari itinerary texts for Savannah Explorers, a Tanzanian safari operator, '
            . 'from ' . $names[$from] . ' to ' . $names[$to] . '. Write natural, polished travel copy for tour operators '
            . 'and their clients. Keep proper names of parks, lodges, camps, places and airlines unchanged '
            . '(e.g. "Ngorongoro Marera Mountain View Lodge", "Tarangire National Park"). Keep numbers, times, prices '
            . 'and blank-line paragraph breaks exactly as in the source; keep a leading "- " list marker when present. '
            . 'A line about the language of the guide ("guida in lingua italiana", "English-speaking guide") becomes a guide '
            . 'speaking ' . $names[$to] . '. Return every item with its id unchanged.';
    $chars = 0;
    foreach ($items as $t) $chars += mb_strlen((string)$t);
    $body = [
        'model'      => ITI_TR_MODEL,
        'max_tokens' => 16000,
        'fallbacks'  => 'default',
        'system'     => $system,
        'output_config' => [
            'effort' => 'low',
            'format' => [
                'type'   => 'json_schema',
                'schema' => [
                    'type' => 'object',
                    'properties' => [
                        'translations' => [
                            'type'  => 'array',
                            'items' => [
                                'type' => 'object',
                                'properties' => ['id' => ['type' => 'string'], 'text' => ['type' => 'string']],
                                'required' => ['id', 'text'],
                                'additionalProperties' => false,
                            ],
                        ],
                    ],
                    'required' => ['translations'],
                    'additionalProperties' => false,
                ],
            ],
        ],
        'messages' => [[
            'role'    => 'user',
            'content' => "Translate each item's text.\n\n" . json_encode(['items' => $list], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
        ]],
    ];
    $resp = iti_ai_call($body, 'translate', $ctx + ['est_output_tokens' => (int)ceil($chars / 3) + 500]);
    $stop = $resp['stop_reason'] ?? '';
    if ($stop === 'refusal')    throw new RuntimeException('The translation request was declined by the model.');
    if ($stop === 'max_tokens') throw new RuntimeException('Translation too long for one request.');

    $json = '';
    foreach ($resp['content'] ?? [] as $block) {
        if (($block['type'] ?? '') === 'text') { $json = $block['text']; break; }
    }
    $data = json_decode($json, true);
    if (!is_array($data) || !isset($data['translations']) || !is_array($data['translations'])) {
        throw new RuntimeException('Unexpected translation response.');
    }
    $out = [];
    foreach ($data['translations'] as $t) {
        if (isset($t['id'], $t['text']) && isset($items[$t['id']])) $out[$t['id']] = (string)$t['text'];
    }
    return $out;
}

/**
 * Translate everything missing in $to for programme $id: first from its main source language, then what is
 * written only in another one (a day text only in English). Throws on an AI / limit error (what was saved stays).
 * Returns ['filled' => n, 'from' => [langs used]].
 */
function iti_translate_program(int $id, string $to, array $ctx = []): array {
    $db = db();
    $st = $db->prepare('SELECT * FROM iti_programs WHERE id = ?');
    $st->execute([$id]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if (!$p) throw new InvalidArgumentException('Program ' . $id . ' not found.');
    $ctx += ['program_id' => $id, 'request_id' => $p['lead_request_id'] ?? null];
    $filled = 0; $used = []; $tried = [];
    foreach (iti_texts_sources($p, $to) as $from) {
        $c = iti_texts_collect($db, $id, $to, false, $from);
        $todo = array_diff_key($c['items'], $tried);
        if (!$todo) continue;
        $tried += $todo;
        $used[] = $from;
        $batches = []; $cur = []; $size = 0;
        foreach ($todo as $k => $it) {
            if ($cur && $size + mb_strlen($it['source']) > ITI_TR_BATCH_CHARS) { $batches[] = $cur; $cur = []; $size = 0; }
            $cur[$k] = $it['source']; $size += mb_strlen($it['source']);
        }
        if ($cur) $batches[] = $cur;
        foreach ($batches as $batch) {
            $r = iti_texts_save($db, $id, $to, iti_tr_call($batch, $from, $to, $ctx), false, $from);
            $filled += $r['written'];
        }
    }
    return ['filled' => $filled, 'from' => $used];
}

/** How many texts of the programme are still missing in $to, from any source language. */
function iti_translate_missing(int $id, string $to): int {
    try {
        $db = db();
        $st = $db->prepare('SELECT * FROM iti_programs WHERE id = ?');
        $st->execute([$id]);
        $p = $st->fetch(PDO::FETCH_ASSOC);
        if (!$p) return 0;
        $keys = [];
        foreach (iti_texts_sources($p, $to) as $from) $keys += iti_texts_collect($db, $id, $to, false, $from)['items'];
        return count($keys);
    } catch (Throwable $e) { return 0; }
}

/**
 * The automatic step: fill what programme $id misses in $to. Never throws — the programme is kept as it is when
 * the AI is off, a limit is reached or the call fails. $ctx: user (['id', 'username'] when there is no session),
 * request_id. Returns ['filled', 'missing' (still missing after), 'error' ('' = none), 'message' (for the seller, '' = nothing to say)].
 */
function iti_translate_fill(int $id, string $to, array $ctx = []): array {
    $out = ['filled' => 0, 'missing' => 0, 'error' => '', 'message' => ''];
    if (!in_array($to, ITI_TEXT_LANGS, true)) return $out;
    $out['missing'] = iti_translate_missing($id, $to);
    if (!$out['missing']) return $out;
    @set_time_limit(280);
    try {
        // Not a button the seller chose: only the Hub's monthly limit and the per-call limit apply, not the person's own.
        $r = iti_translate_program($id, $to, $ctx + ['hub_limit_only' => true]);
        $out['filled'] = $r['filled'];
    } catch (Throwable $e) {
        $out['error'] = $e->getMessage();
        error_log('iti_translate_fill #' . $id . ' (' . $to . '): ' . $e->getMessage());
    }
    $out['missing'] = iti_translate_missing($id, $to);
    $lang = strtoupper($to);
    if ($out['filled']) $out['message'] = $out['filled'] . ' text' . ($out['filled'] > 1 ? 's' : '') . ' translated into ' . $lang . ' with AI: read them before sending.';
    if ($out['missing']) $out['message'] = trim($out['message'] . ' ' . $out['missing'] . ' text' . ($out['missing'] > 1 ? 's are' : ' is')
        . ' still not in ' . $lang . ' (they show in another language)' . ($out['error'] !== '' ? ': ' . $out['error'] : '') . ' — press "Translate missing texts" in the editor.');
    return $out;
}
