<?php
/**
 * Size guide pulled from the product description (Tamineto imports write it as plain paragraphs):
 *   «سایز 6 تا 9 ماه:<br>– قد تیشرت: 28<br>– پهنا: 27» → table rows; other size/measure notes → list below.
 */
defined('ABSPATH') || exit;

/** «قدآستین» → «قد آستین», «دورران» → «دور ران». */
function kidara_size_col(string $k): string
{
    $k = trim(preg_replace('/\s+/u', ' ', $k));
    return trim(preg_replace('/^(قد|دور)(?=\S)/u', '$1 ', $k));
}

/** One-line measurements (Parsa Mod): «سایز 45: قد46 /پهنا35 /قدآستین40» → ['45', ['قد' => '46', ...]]. */
function kidara_size_inline(string $line): ?array
{
    $l = strtr($line, ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9']);
    if (!preg_match('/^سایز\s*([^:：]{1,30}?)\s*[:：]\s*(.+)$/u', $l, $m)) return null;
    $vals = [];
    foreach (preg_split('#\s*[/،,]\s*#u', $m[2]) as $part) {
        if (preg_match('/^([^\d.]+?)\s*\.?\s*(\d+(?:\.\d+)?)\s*(?:سانت\S*)?$/u', trim($part), $kv)) {
            $vals[kidara_size_col($kv[1])] = $kv[2];
        }
    }
    return $vals ? [trim($m[1]), $vals] : null;
}

function kidara_size_guide(WC_Product $product): ?array
{
    // Stored table (Nahal: read from the supplier's product page by inc/dropship.php).
    $t = $product->get_meta('_kd_size_table');
    if (is_array($t) && !empty($t['rows'])) {
        return ['cols' => $t['cols'], 'rows' => $t['rows'], 'notes' => []];
    }
    $desc = (string) $product->get_description();
    // HTML table whose first column is the size (Sepin).
    if (preg_match_all('#<table\b.*?</table>#isu', $desc, $tbs)) {
        foreach ($tbs[0] as $tb) {
            preg_match_all('#<tr\b.*?</tr>#isu', $tb, $trs);
            $grid = [];
            foreach ($trs[0] as $tr) {
                preg_match_all('#<t[hd]\b[^>]*>(.*?)</t[hd]>#isu', $tr, $cs);
                $cells = array_map(fn($c) => trim(preg_replace('/\s+/u', ' ', html_entity_decode(wp_strip_all_tags($c), ENT_QUOTES, 'UTF-8'))), $cs[1]);
                if (array_filter($cells, 'strlen')) $grid[] = $cells;
            }
            if (count($grid) < 2 || !preg_match('/سایز|اندازه|سن/u', $grid[0][0] ?? '')) continue;
            $cols = array_map('kidara_size_col', array_slice($grid[0], 1));
            $rows = [];
            foreach (array_slice($grid, 1) as $r) {
                if (($r[0] ?? '') === '') continue;
                $rows[$r[0]] = array_combine($cols, array_pad(array_slice($r, 1, count($cols)), count($cols), '—'));
            }
            if ($rows && $cols) return ['cols' => $cols, 'rows' => $rows, 'notes' => []];
        }
    }
    if ($desc === '' || !preg_match_all('#<p[^>]*>(.*?)</p>#su', wpautop($desc), $ps)) {
        return null;
    }
    $rows = [];
    $cols = [];
    $notes = [];
    foreach ($ps[1] as $p) {
        $lines = array_values(array_filter(array_map(
            fn($l) => trim(html_entity_decode(wp_strip_all_tags($l), ENT_QUOTES, 'UTF-8')),
            preg_split('#<br\s*/?>#i', $p)
        ), 'strlen'));
        if (!$lines) continue;
        // One line per size inside a paragraph: keep those rows, plus any size/measure hint lines.
        $inline = 0;
        foreach ($lines as $l) {
            if ($r = kidara_size_inline($l)) {
                $rows[$r[0]] = $r[1];
                foreach ($r[1] as $k => $_) $cols[$k] = true;
                $inline++;
            }
        }
        if ($inline) {
            $rest = array_values(array_filter($lines, fn($l) => !kidara_size_inline($l) && preg_match('/اندازه|سانت/u', $l)));
            if ($rest) $notes[] = $rest;
            continue;
        }
        $head = $lines[0];
        // Measurement block: heading «سایز …:» followed by «– key: value» lines.
        if (preg_match('/^سایز\s*(.+?)\s*[:：]$/u', $head, $m) && count($lines) > 1) {
            $vals = [];
            foreach (array_slice($lines, 1) as $l) {
                if (preg_match('/^[–\-•]\s*(.+?)\s*[:：]\s*(.+)$/u', $l, $kv)) {
                    $vals[$kv[1]] = $kv[2];
                    $cols[$kv[1]] = true;
                }
            }
            if ($vals) { $rows[$m[1]] = $vals; continue; }
        }
        $text = implode(' ', $lines);
        if (preg_match('/سایز|اندازه/u', $text) && !preg_match('/^[^:：]{0,60}[:：]$/u', $text)) {
            $notes[] = $lines;
        } elseif (preg_match('/سایز|اندازه/u', $text) && $rows === []) {
            // lone heading like «سایزبندی دقیق محصول:» — skip
        }
    }
    if (!$rows) {
        // Free-form size text (Sepin): show everything from the first size mention on, as written.
        $all = [];
        foreach ($ps[1] as $p) {
            foreach (preg_split('#<br\s*/?>#i', $p) as $l) {
                $l = trim(preg_replace('/\s+/u', ' ', html_entity_decode(wp_strip_all_tags($l), ENT_QUOTES, 'UTF-8')), " \u{00a0}");
                if ($l !== '') $all[] = $l;
            }
        }
        $start = null;
        foreach ($all as $i => $l) if (preg_match('/سایز|اندازه/u', $l)) { $start = $i; break; }
        $notes = $start === null ? [] : [array_slice($all, $start, 30)];
        // a lone heading with no numbers is no guide
        if ($notes && !preg_grep('/[0-9۰-۹]/u', $notes[0])) $notes = [];
    }
    if (!$rows && !$notes) {
        return null;
    }
    return ['cols' => array_keys($cols), 'rows' => $rows, 'notes' => $notes];
}

function kidara_size_guide_render(WC_Product $product): void
{
    $g = kidara_size_guide($product);
    if (!$g) return;
    ?>
    <section class="kd-size-guide mb-4 rounded-2xl border border-border bg-[#faf8f5] p-3 min-[768px]:p-4" aria-label="سایزبندی">
        <h2 class="m-0 mb-2 flex items-center gap-1.5 text-[15px] font-bold text-heading"><?= kidara_icon('ruler', 'text-[18px]') ?>سایزبندی<?php if ($g['rows']) : ?> <span class="text-xs font-normal text-muted">(سانتی‌متر)</span><?php endif; ?></h2>
        <?php if ($g['rows']) : ?>
            <div class="overflow-x-auto">
                <table class="w-full border-collapse text-center text-[13px]">
                    <thead><tr class="text-heading">
                        <th class="whitespace-nowrap border-b border-border px-2 py-1.5 font-bold">سایز</th>
                        <?php foreach ($g['cols'] as $c) : ?><th class="whitespace-nowrap border-b border-border px-2 py-1.5 font-bold"><?= esc_html($c) ?></th><?php endforeach; ?>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($g['rows'] as $size => $vals) : ?>
                        <tr class="border-b border-border/60 last:border-0">
                            <td class="whitespace-nowrap px-2 py-1.5 font-bold text-heading"><?= esc_html(kidara_fa((string) $size)) ?></td>
                            <?php foreach ($g['cols'] as $c) : ?><td class="whitespace-nowrap px-2 py-1.5"><?= esc_html(kidara_fa((string) ($vals[$c] ?? '—'))) ?></td><?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        <?php foreach ($g['notes'] as $lines) : ?>
            <div class="mt-2 text-[13px] leading-6 first:mt-0">
                <?php foreach ($lines as $l) : ?><div><?= esc_html(kidara_fa($l)) ?></div><?php endforeach; ?>
            </div>
        <?php endforeach; ?>
    </section>
    <?php
}
