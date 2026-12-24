<?php

declare(strict_types=1);

namespace App\Agent;

/** The recipient text and the operator notes stay separate all the way to the clipboard. */
final class CustomerReply
{
    public static function format(string $locale): string
    {
        return " Return one JSON object only. Determine operator_language from the operator's question (fallback $locale), "
            ."and language from the customer's own message, not quoted support replies. Use lowercase ISO language codes. "
            .'Schema: {"operator_language":"it","language":"de","draft":"...","translation":"...","explanation":"...","findings":[1,2]}. '
            .'The preceding drafting rules apply to draft. Use plain text with line breaks, no markup or inline citations. '
            .'List all supporting finding numbers in findings. Use null for translation if languages match, otherwise translate the entire draft faithfully into operator_language. '
            .'In explanation give the operator a concise practical rationale in operator_language: which customer concern the wording addresses and what the evidence does or does not confirm. '
            .'No internal reasoning, new facts, sensitive data or unsupported advice. If insufficient, return {}.';
    }

    public static function blocks(string $json, VerifiedSynthesisStream $stream, bool $singleDocument, \Closure $mask, array $actions = []): array
    {
        $data = json_decode($json, true, 8);
        if (! is_array($data)) return [];
        foreach (['operator_language', 'language'] as $key) {
            if (! is_string($data[$key] ?? null) || ! preg_match('/^[a-z]{2,3}$/D', $data[$key])) return [];
        }
        $operator = $data['operator_language'];
        $recipient = $data['language'];
        $fields = $operator === $recipient ? ['draft', 'explanation'] : ['translation', 'draft', 'explanation'];
        foreach ($fields as $field) {
            if (! is_string($data[$field] ?? null)) return [];
            $value = trim($mask($data[$field]));
            if ($value === '' || mb_strlen($value) > 4000 || str_contains($value, '[[')) return [];
            $data[$field] = $value;
        }
        $draft = $data['draft'];
        foreach ($actions as $action) {
            if (! str_contains($draft, $action)) return [];
        }
        if (! $singleDocument) {
            $refs = $data['findings'] ?? null;
            if (! is_array($refs) || ! array_is_list($refs) || ! $refs || array_filter($refs, fn ($n) => ! is_int($n) || $n < 1)) return [];
            $draft .= ' [[F:'.implode(',', $refs).']]';
        }
        $verified = $stream->parse($draft);
        if (count($verified) !== 1 || $stream->rejected()) return [];
        if ($operator !== $recipient && ($data['translation'] === $data['draft']
            || ! VerifiedSynthesisStream::sameValues($data['draft'], $data['translation']))) return [];
        if (! VerifiedSynthesisStream::supportedValues($data['explanation'], $data['draft'])) return [];

        return array_map(static fn ($field) => ['section' => $field,
            'language' => $field === 'draft' ? $recipient : $operator,
            'text' => $data[$field], 'sources' => $verified[0]['sources']], $fields);
    }
}
