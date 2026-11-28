<?php

declare(strict_types=1);

namespace FixtureForge;

/** Counts of what was changed. Holds names (header, parameter, key) but never values. */
final class RedactionSummary
{
    public int $exchanges = 0;
    public int $headersRemoved = 0;
    public int $cookiesRemoved = 0;
    public int $queryParamsRedacted = 0;
    public int $jsonValuesRedacted = 0;
    public int $formFieldsRedacted = 0;
    public int $identifiersReplaced = 0;
    public int $distinctIdentifiers = 0;
    public int $hostsReplaced = 0;
    public int $bodiesOmitted = 0;
    public int $timingFieldsDropped = 0;

    /** @var array<string, true> */
    public array $removedHeaderNames = [];

    /** @var array<string, true> */
    public array $redactedQueryNames = [];

    /** @var array<string, true> */
    public array $omittedBodyTypes = [];

    /** @return array<string, int> */
    public function counts(): array
    {
        return [
            'exchanges' => $this->exchanges,
            'headers_removed' => $this->headersRemoved,
            'cookies_removed' => $this->cookiesRemoved,
            'query_params_redacted' => $this->queryParamsRedacted,
            'json_values_redacted' => $this->jsonValuesRedacted,
            'form_fields_redacted' => $this->formFieldsRedacted,
            'identifiers_replaced' => $this->identifiersReplaced,
            'distinct_identifiers' => $this->distinctIdentifiers,
            'hosts_replaced' => $this->hostsReplaced,
            'bodies_omitted' => $this->bodiesOmitted,
        ];
    }

    public function render(string $source, string $placeholderHost): string
    {
        $names = static function (array $set): string {
            $keys = array_keys($set);
            sort($keys, SORT_STRING);
            $shown = array_slice($keys, 0, 12);

            return $keys === [] ? '' : ' (' . implode(', ', array_map([Text::class, 'printable'], $shown)) . (count($keys) > 12 ? ', ...' : '') . ')';
        };
        $lines = [
            sprintf('Redaction summary for %s (%d exchange%s):', Text::printable($source), $this->exchanges, $this->exchanges === 1 ? '' : 's'),
            sprintf('  headers removed:           %d%s', $this->headersRemoved, $names($this->removedHeaderNames)),
            sprintf('  cookies removed:           %d', $this->cookiesRemoved),
            sprintf('  query parameters redacted: %d%s', $this->queryParamsRedacted, $names($this->redactedQueryNames)),
            sprintf('  JSON values redacted:      %d', $this->jsonValuesRedacted),
            sprintf('  form fields redacted:      %d', $this->formFieldsRedacted),
            sprintf('  identifiers replaced:      %d (%d distinct)', $this->identifiersReplaced, $this->distinctIdentifiers),
            sprintf('  hosts replaced:            %d (now %s)', $this->hostsReplaced, $placeholderHost),
            sprintf('  bodies omitted:            %d%s', $this->bodiesOmitted, $names($this->omittedBodyTypes)),
            'Review the output before sharing it: automatic sanitization does not guarantee anonymization.',
        ];

        return implode("\n", $lines) . "\n";
    }
}
