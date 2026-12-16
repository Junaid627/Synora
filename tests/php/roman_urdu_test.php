<?php
declare(strict_types=1);

/** Roman Urdu checks for the PHP side.  php tests/php/roman_urdu_test.php   (needs the project .env + database for the DB-backed checks) */
require dirname(__DIR__, 2) . '/core/Bootstrap.php';

$samples = json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/ai-service/tests/roman_urdu_samples.json'), true);
$pass = 0;
$fail = 0;
$ck = static function (string $name, bool $ok, string $extra = '') use (&$pass, &$fail): void {
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . ($ok ? '' : " $extra") . "\n";
};

foreach ($samples['roman'] as $t) {
    $ck("detects Roman Urdu: $t", RomanUrdu::looks($t));
}
foreach ($samples['not_roman'] as $t) {
    $ck('does not flag: ' . ($t === '' ? '(empty)' : $t), !RomanUrdu::looks($t));
}

// Other languages keep the exact existing prompt: RomanUrdu::prompt() must return null for them.
foreach ([['How are you?', 'auto', 'ur'], ['How are you?', 'en', 'ar'], ['آپ کیسے ہیں', 'auto', 'en'], ['你好', 'zh', 'en'], ['كيف حالك', 'auto', 'en'], ['mujhe kal jana hai', 'en', 'ar']] as [$text, $src, $tgt]) {
    $ck("unchanged prompt for $src->$tgt: $text", RomanUrdu::prompt($text, $src, $tgt, 'X') === null);
}
// Roman Urdu in / out
[$sys, $usr] = RomanUrdu::prompt('mujhe kal meeting mein jana hai', 'auto', 'en');
$ck('Roman Urdu -> English: dedicated prompt with examples', str_contains($sys, 'Roman Urdu') && str_contains($sys, 'Examples:') && $usr === "Roman Urdu: mujhe kal meeting mein jana hai\nEnglish:");
$ck('explicit source ur-Latn is honoured even for short text', RomanUrdu::prompt('ok', 'ur-Latn', 'en') !== null);
[$sys, $usr] = RomanUrdu::prompt('How are you?', 'en', 'ur-Latn');
$ck('English -> Roman Urdu prompt', str_contains($sys, 'You write Roman Urdu') && $usr === "Write in Roman Urdu:\nHow are you?");
[$sys, $usr] = RomanUrdu::prompt('mujhe kal jana hai', 'auto', 'ar', 'Arabic');
$ck('Roman Urdu -> Arabic prompt names the target', str_contains($sys, 'Arabic') && !str_contains($sys, 'Examples:') && $usr === "Translate from Roman Urdu into Arabic:\nmujhe kal jana hai");

// Through the real assistant code path (database-backed)
$old = AiService::buildMessages([], 'translate', 'How are you?', ['target_language' => 'ur']);
$ck('assistant: English -> Urdu prompt is the original one', str_contains($old[0]['content'], 'You are a translation engine.') && str_contains($old[1]['content'], 'Translate the following text into Urdu:'), json_encode($old));
$rom = AiService::buildMessages([], 'translate', 'mujhe kal meeting mein jana hai', ['target_language' => 'en']);
$ck('assistant: Roman Urdu text auto-detected -> Roman prompt', str_contains($rom[0]['content'], 'Roman Urdu: Urdu written with English letters'));
$eng = AiService::buildMessages([], 'translate', 'Please send the report', ['target_language' => 'en']);
$ck('assistant: plain English -> original prompt', str_contains($eng[0]['content'], 'You are a translation engine.'));
$chat = AiService::buildMessages([['role' => 'user', 'content' => 'hi']], 'chat', 'mujhe kal meeting mein jana hai');
$ck('assistant: normal chat is untouched', str_contains($chat[0]['content'], 'You are Aurevo AI'));

// Built-in language is always offered, existing ones are untouched
$codes = SettingsService::languageCodes();
$ck('Roman Urdu is offered right after Urdu', array_search('ur-Latn', $codes, true) === array_search('ur', $codes, true) + 1, json_encode($codes));
$ck('existing languages still present', !array_diff(['ur', 'ar', 'en', 'zh'], $codes));
$ck('language display name', AiService::languageName('ur-Latn') === 'Roman Urdu');

echo "\nPASSED: $pass   FAILED: $fail\n";
exit($fail ? 1 : 0);
