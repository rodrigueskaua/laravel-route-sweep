<?php

namespace RodriguesKaua\RouteSweep;

final class HtmlReport
{
    /**
     * @param  list<Result>  $results
     * @param  list<Target>  $skipped
     * @param  list<array{route: string, reasons: list<string>}>  $problems
     * @param  array<string, mixed>  $meta
     * @param  array<string, array{queries: int, repeated: int, time_ms: float}>  $previous
     */
    public function render(array $results, array $skipped, array $problems, array $meta, array $previous = []): string
    {
        $data = json_encode([
            'meta' => $meta,
            'routes' => array_map(fn (Result $result) => $result->toArray(), $results),
            'skipped' => array_map(fn (Target $target) => ['uri' => $target->uri, 'reason' => $target->skipped], $skipped),
            'problems' => $problems,
            'previous' => (object) $previous,
            't' => trans('route-sweep::messages'),
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $title = htmlspecialchars(trans('route-sweep::messages.ui_title').' · '.($meta['app'] ?? 'Laravel'), ENT_QUOTES);

        return str_replace(
            ['/*__FONTS__*/', '__LANG__', '__TITLE__', '__DATA__'],
            [$this->fonts(), htmlspecialchars((string) ($meta['locale'] ?? 'en'), ENT_QUOTES), $title, $data],
            (string) file_get_contents(__DIR__.'/../resources/report.html')
        );
    }

    private function fonts(): string
    {
        $faces = [
            ['figtree-latin-variable.woff2', 'Figtree', '300 900'],
        ];

        $css = '';

        foreach ($faces as [$file, $family, $weight]) {
            $css .= sprintf(
                '@font-face{font-family:"%s";font-style:normal;font-weight:%s;font-display:swap;src:url(data:font/woff2;base64,%s) format("woff2")}',
                $family,
                $weight,
                base64_encode((string) file_get_contents(__DIR__.'/../resources/fonts/'.$file))
            );
        }

        return $css;
    }
}
