<?php
// Mitarbeitsbild: Profil, Plausibilitätsprüfung und Grundlage.
//
// Der MA-Vorschlag (lib/report_evaluation.php) entsteht weiterhin nur aus dem
// Eindruck. Die übrigen Felder eines Mitarbeitseintrags (Beobachtungsbereich,
// Kriterien, Leistungsart, Anlass, Unterrichtsphase, Sozialform, Hausübung,
// LBV-Zuordnung) verändern die Zahl bewusst NICHT:
//   - Details sind optional; würden sie rechnen, bekämen Schüler:innen mit
//     ausführlich dokumentierten Einträgen eine andere Rechnung.
//   - Ein Eindruck würde sonst doppelt zählen.
//   - LBV: bewertet wird die Leistung, nicht Sozialform oder Anlass.
// Stattdessen beschreiben sie den Vorschlag: Wo ist jemand stark (Profil),
// passt die Zahl zu den Notendefinitionen der LBV § 14 (Plausibilität) und
// wie breit ist die Beobachtung (Grundlage).
//
// Alle Funktionen sind rein (keine Datenbankzugriffe) bis auf
// participation_profile_area_catalog().

require_once __DIR__.'/helpers.php';

/** Aktive Beobachtungsbereiche (Achse 1) in ihrer Reihenfolge. */
function participation_profile_area_catalog(PDO $pdo): array {
  try {
    $st = $pdo->query("SELECT label, sort FROM participation_options
                       WHERE opt_type='observation_group' AND scope='global'
                         AND active=1 AND IFNULL(archived,0)=0 AND IFNULL(observation_axis,1)=1
                       ORDER BY sort, label");
    $out = [];
    foreach($st->fetchAll() as $row){
      $label = trim((string)$row['label']);
      if($label !== '' && !in_array($label, $out, true)) $out[] = $label;
    }
    return $out;
  } catch(Throwable $e){
    return [];
  }
}

function participation_profile_num(float $value, int $decimals = 1, bool $signed = true): string {
  $txt = number_format($value, $decimals, ',', '.');
  if($signed && $value > 0.0001) $txt = '+'.$txt;
  if($txt === '-0,0' || $txt === '+0,0') $txt = '0,0';
  return $txt;
}

/** Einordnung eines Durchschnitts auf der Skala −2 … +2. */
function participation_profile_avg_label(?float $avg): array {
  if($avg === null) return ['tone'=>'neutral','label'=>'ohne Wertung'];
  if($avg >= 1.2)  return ['tone'=>'positive','label'=>'deutlich stark'];
  if($avg >= 0.4)  return ['tone'=>'positive','label'=>'eher stark'];
  if($avg > -0.4)  return ['tone'=>'neutral','label'=>'unauffällig / gemischt'];
  if($avg > -1.2)  return ['tone'=>'critical','label'=>'eher schwach'];
  return ['tone'=>'critical','label'=>'deutlich schwach'];
}

function participation_profile_is_transfer_area(string $label): bool {
  $l = mb_strtolower($label);
  foreach(['anwend','transfer','gestalt','eigene lösung','eigene loesung','eigenständ','eigenstaend'] as $needle){
    if(mb_strpos($l, $needle) !== false) return true;
  }
  return false;
}

function participation_profile_is_group_social(string $label): bool {
  $label = trim($label);
  return $label !== '' && mb_strtolower($label) !== 'alleinarbeit' && mb_strtolower($label) !== 'einzelarbeit';
}

/**
 * Aggregiert Einträge je Merkmal.
 * @param array $events Liste: score (int|null), class ('positive'|'neutral'|'negative'|null), <key> (array of labels)
 */
function participation_profile_aggregate(array $events, string $key): array {
  $out = [];
  foreach($events as $ev){
    foreach(array_unique((array)($ev[$key] ?? [])) as $label){
      $label = (string)$label;
      if($label === '') continue;
      if(!isset($out[$label])) $out[$label] = ['label'=>$label,'n'=>0,'pos'=>0,'neu'=>0,'neg'=>0,'sum'=>0,'scored'=>0];
      $out[$label]['n']++;
      $c = $ev['class'] ?? null;
      if($c === 'positive') $out[$label]['pos']++;
      elseif($c === 'negative') $out[$label]['neg']++;
      elseif($c === 'neutral') $out[$label]['neu']++;
      if(($ev['score'] ?? null) !== null){
        $out[$label]['sum'] += (int)$ev['score'];
        $out[$label]['scored']++;
      }
    }
  }
  foreach($out as $label => $row){
    $avg = $row['scored'] > 0 ? $row['sum'] / $row['scored'] : null;
    $out[$label]['avg'] = $avg;
    $out[$label] += participation_profile_avg_label($avg);
  }
  return $out;
}

/**
 * Baut das Mitarbeitsbild einer Schülerin / eines Schülers.
 *
 * @param array $events   je Eintrag: score, class, reason, phase, social, homework,
 *                        areas[], criteria[], perf[], lbv[]
 * @param array $catalog  Beobachtungsbereiche (Labels) in Anzeigereihenfolge
 * @param int|null $proposalValue MA-Vorschlag 1–5 oder null
 */
function participation_profile_build(array $events, array $catalog, ?int $proposalValue): array {
  $n = count($events);

  // ---------- 1. Profil ----------
  $areaAgg = participation_profile_aggregate($events, 'areas');
  $areas = [];
  foreach($catalog as $label){
    $areas[] = $areaAgg[$label] ?? ['label'=>$label,'n'=>0,'pos'=>0,'neu'=>0,'neg'=>0,'avg'=>null,'tone'=>'neutral','label_text'=>'noch nicht beobachtet'];
    unset($areaAgg[$label]);
  }
  foreach($areaAgg as $row) $areas[] = $row; // eigene / ältere Bereiche
  foreach($areas as $i => $row){
    if(!isset($row['label_text'])){
      $areas[$i]['label_text'] = $row['n'] > 0 ? participation_profile_avg_label($row['avg'])['label'] : 'noch nicht beobachtet';
    }
  }

  $criteria = array_values(participation_profile_aggregate($events, 'criteria'));
  usort($criteria, static fn($a, $b) => ($b['n'] <=> $a['n']) ?: strcasecmp($a['label'], $b['label']));
  $criteria = array_slice($criteria, 0, 6);
  foreach($criteria as $i => $row) $criteria[$i]['label_text'] = participation_profile_avg_label($row['avg'])['label'];

  $untagged = 0;
  foreach($events as $ev){ if(empty($ev['areas'])) $untagged++; }

  // ---------- 2. Plausibilität ----------
  $hints = [];
  $observed = array_values(array_filter($areas, static fn($a) => $a['n'] > 0));
  if($proposalValue !== null && $n > 0){
    $transferPositive = 0;
    foreach($events as $ev){
      if(($ev['class'] ?? null) !== 'positive') continue;
      foreach((array)($ev['areas'] ?? []) as $label){
        if(participation_profile_is_transfer_area((string)$label)){ $transferPositive++; break; }
      }
    }
    if($proposalValue <= 2 && $transferPositive === 0){
      $hints[] = [
        'tone' => 'warning',
        'text' => $proposalValue === 1
          ? 'Für „Sehr gut“ verlangt die LBV (§ 14) deutliche Eigenständigkeit bzw. die selbständige Anwendung auf neuartige Aufgaben. Dazu gibt es noch keinen positiven Eintrag in einem Bereich wie „Anwenden / Transfer“ oder „Gestalten / Eigene Lösung“.'
          : 'Für „Gut“ verlangt die LBV (§ 14) merkliche Ansätze zur Eigenständigkeit bzw. zur Anwendung auf neuartige Aufgaben. Dazu gibt es noch keinen positiven Eintrag in einem Bereich wie „Anwenden / Transfer“ oder „Gestalten / Eigene Lösung“.',
      ];
    }
    if($proposalValue <= 2){
      foreach($observed as $a){
        if($a['n'] >= 2 && $a['avg'] !== null && $a['avg'] <= -0.4){
          $hints[] = ['tone'=>'warning','text'=>'Trotz guter Gesamttendenz eher schwach in „'.$a['label'].'“ (Ø '.participation_profile_num((float)$a['avg']).' aus '.$a['n'].' Einträgen).'];
        }
      }
    }
    if($proposalValue >= 3){
      foreach($observed as $a){
        if($a['n'] >= 2 && $a['avg'] !== null && $a['avg'] >= 0.4){
          $hints[] = ['tone'=>'info','text'=>'Stärke in „'.$a['label'].'“ (Ø '.participation_profile_num((float)$a['avg']).' aus '.$a['n'].' Einträgen) – im Gespräch und bei der Förderung nutzbar.'];
        }
      }
    }
    // Kritische Eindrücke gehäuft in einer Situation?
    if($proposalValue >= 4){
      $negEvents = array_values(array_filter($events, static fn($e) => ($e['class'] ?? null) === 'negative'));
      $negCount = count($negEvents);
      if($negCount >= 3){
        foreach(['reason'=>'Anlass','phase'=>'Unterrichtsphase'] as $field => $fieldLabel){
          $cnt = [];
          foreach($negEvents as $e){ $v = trim((string)($e[$field] ?? '')); if($v !== '') $cnt[$v] = ($cnt[$v] ?? 0) + 1; }
          if(!$cnt) continue;
          arsort($cnt);
          $top = (string)array_key_first($cnt);
          $all = 0;
          foreach($events as $e){ if(trim((string)($e[$field] ?? '')) === $top) $all++; }
          if($cnt[$top] / $negCount >= 0.75 && $all / max(1, $n) < 0.6){
            $hints[] = ['tone'=>'info','text'=>'Die kritischen Eindrücke stammen überwiegend aus einer Situation ('.$fieldLabel.' „'.$top.'“: '.$cnt[$top].' von '.$negCount.'). Ein gezielter Blick auf diese Situation kann sich lohnen.'];
            break;
          }
        }
      }
    }
    // Positive Eindrücke fast nur in Gruppen-/Partnerarbeit?
    $posEvents = array_values(array_filter($events, static fn($e) => ($e['class'] ?? null) === 'positive'));
    $posWithSocial = array_values(array_filter($posEvents, static fn($e) => trim((string)($e['social'] ?? '')) !== ''));
    if(count($posWithSocial) >= 3){
      $group = count(array_filter($posWithSocial, static fn($e) => participation_profile_is_group_social((string)$e['social'])));
      if($group / count($posWithSocial) >= 0.75 && $proposalValue <= 3){
        $hints[] = ['tone'=>'warning','text'=>'Die positiven Eindrücke stammen überwiegend aus Gruppen- oder Partnerarbeit ('.$group.' von '.count($posWithSocial).'). Die Einzelleistung ist damit weniger klar belegt.'];
      }
    }
    if($n >= 4 && $untagged / $n > 0.5){
      $hints[] = ['tone'=>'info','text'=>'Bei '.$untagged.' von '.$n.' Einträgen fehlt der Beobachtungsbereich. Das Profil ist entsprechend unvollständig.'];
    }
  }
  $plausibility = [
    'hints' => $hints,
    'ok' => $proposalValue !== null && !array_filter($hints, static fn($h) => $h['tone'] === 'warning'),
    'has_proposal' => $proposalValue !== null,
  ];

  // ---------- 3. Grundlage ----------
  $distinct = static function(array $events, string $field, bool $multi = false): array {
    $set = [];
    foreach($events as $e){
      $vals = $multi ? (array)($e[$field] ?? []) : [trim((string)($e[$field] ?? ''))];
      foreach($vals as $v){ $v = trim((string)$v); if($v !== '') $set[$v] = ($set[$v] ?? 0) + 1; }
    }
    arsort($set);
    return $set;
  };
  $areaSet = $distinct($events, 'areas', true);
  $perfSet = $distinct($events, 'perf', true);
  $reasonSet = $distinct($events, 'reason');
  $phaseSet = $distinct($events, 'phase');
  $lbvSet = $distinct($events, 'lbv', true);
  ksort($lbvSet);
  $catalogCount = max(1, count($catalog));
  $areaCovered = count(array_intersect(array_keys($areaSet), $catalog));

  $dims = [];
  $dims[] = ['key'=>'areas','label'=>'Beobachtungsbereiche','known'=>(bool)$areaSet,
             'value'=>$areaSet ? $areaCovered.' von '.$catalogCount : 'nicht erfasst',
             'good'=>$areaCovered >= min(3, $catalogCount)];
  $dims[] = ['key'=>'perf','label'=>'Leistungsarten','known'=>(bool)$perfSet,
             'value'=>$perfSet ? implode(', ', array_keys($perfSet)) : 'nicht erfasst',
             'good'=>count($perfSet) >= 2];
  $dims[] = ['key'=>'reason','label'=>'Anlässe','known'=>(bool)$reasonSet,
             'value'=>(string)count($reasonSet),
             'good'=>count($reasonSet) >= 3];
  $dims[] = ['key'=>'phase','label'=>'Unterrichtsphasen','known'=>(bool)$phaseSet,
             'value'=>$phaseSet ? (string)count($phaseSet) : 'nicht erfasst',
             'good'=>count($phaseSet) >= 2];
  $dims[] = ['key'=>'lbv','label'=>'LBV § 4','known'=>(bool)$lbvSet,
             'value'=>$lbvSet ? implode(', ', array_keys($lbvSet)) : 'keine Zuordnung',
             'good'=>count($lbvSet) >= 3];

  $known = array_values(array_filter($dims, static fn($d) => $d['known']));
  $good = count(array_filter($known, static fn($d) => $d['good']));
  $ratio = $known ? $good / count($known) : 0;
  if($n === 0){
    $level = ['level'=>'none','label'=>'keine Einträge','tone'=>'neutral'];
  } elseif($n < 3 || $ratio < 0.4){
    $level = ['level'=>'thin','label'=>'schmal','tone'=>'critical'];
  } elseif($ratio < 0.75 || $n < 6){
    $level = ['level'=>'ok','label'=>'ausreichend','tone'=>'neutral'];
  } else {
    $level = ['level'=>'broad','label'=>'breit','tone'=>'positive'];
  }

  $todo = [];
  if($n > 0){
    if($areaSet){
      $missing = array_values(array_diff($catalog, array_keys($areaSet)));
      if($missing) $todo[] = 'Noch nicht beobachtet: „'.implode('“, „', $missing).'“.';
    }
    if(count($perfSet) === 1 && $n >= 3){
      $todo[] = 'Alle Einträge mit Leistungsart sind „'.array_key_first($perfSet).'“. Eine andere Leistungsart würde das Bild ergänzen.';
    }
    if($reasonSet && $n >= 4){
      $topReason = (string)array_key_first($reasonSet);
      if($reasonSet[$topReason] / $n >= 0.8){
        $todo[] = $reasonSet[$topReason].' von '.$n.' Einträgen stammen aus „'.$topReason.'“.';
      }
    }
    if(count($phaseSet) === 1 && $n >= 4){
      $todo[] = 'Alle Einträge mit Phase stammen aus „'.array_key_first($phaseSet).'“.';
    }
    if(!isset($lbvSet['b']) && $n >= 3){
      $todo[] = 'Kein Beleg zu § 4 b (Hausübung / Sicherung des Unterrichtsertrags).';
    }
  }
  $coverage = $level + ['dims'=>$dims,'todo'=>array_slice($todo, 0, 4),'n'=>$n];

  return [
    'n' => $n,
    'areas' => $areas,
    'criteria' => $criteria,
    'untagged' => $untagged,
    'plausibility' => $plausibility,
    'coverage' => $coverage,
  ];
}

/** Ein Profilbalken auf der Skala −2 … +2 (Mitte = 0). */
function participation_profile_bar_html(array $row): string {
  $n = (int)$row['n'];
  $avg = $row['avg'];
  $tone = $n > 0 ? (string)($row['tone'] ?? 'neutral') : 'empty';
  $fill = '';
  if($n > 0 && $avg !== null){
    $width = min(50, abs((float)$avg) / 2 * 50);
    $left = $avg >= 0 ? 50 : 50 - $width;
    $fill = '<span class="mb-bar-fill" style="left:'.number_format($left, 1, '.', '').'%;width:'.number_format(max($width, 1.2), 1, '.', '').'%"></span>';
  }
  $value = $n > 0
    ? ($avg !== null ? 'Ø '.participation_profile_num((float)$avg) : 'ohne Wertung')
    : '–';
  $meta = $n > 0
    ? $n.' '.($n === 1 ? 'Eintrag' : 'Einträge').' · '.(int)$row['pos'].' pos / '.(int)$row['neu'].' neu / '.(int)$row['neg'].' neg'
    : 'noch nicht beobachtet';
  $aria = $row['label'].': '.($n > 0 ? $value.', '.($row['label_text'] ?? '').', '.$meta : 'noch nicht beobachtet');
  return '<div class="mb-row" data-tone="'.h($tone).'" role="img" aria-label="'.h($aria).'">'
    .'<span class="mb-row-label">'.h((string)$row['label']).'</span>'
    .'<span class="mb-bar" aria-hidden="true"><span class="mb-bar-mid"></span>'.$fill.'</span>'
    .'<span class="mb-row-value">'.h($value).'</span>'
    .'<span class="mb-row-meta">'.h($meta).'</span>'
    .'</div>';
}

/** HTML-Block „Mitarbeitsbild“. */
function participation_profile_render(array $profile, array $proposal = []): string {
  if(empty($profile) || (int)($profile['n'] ?? 0) === 0){
    return '<section class="mb-card"><div class="mb-head"><h3>Mitarbeitsbild</h3></div><p class="muted" style="margin:0">Noch keine bewertungsrelevanten Mitarbeitseinträge im gewählten Zeitraum.</p></section>';
  }
  $cov = $profile['coverage'];
  $pl = $profile['plausibility'];
  $out = '<section class="mb-card">';
  $out .= '<div class="mb-head"><h3>Mitarbeitsbild</h3>'
    .'<span class="report-chip '.h((string)$cov['tone']).'">Grundlage: '.h((string)$cov['label']).'</span>'
    .'<span class="mb-head-note">Beschreibt den MA-Vorschlag – die Zahl selbst entsteht weiterhin nur aus dem Eindruck.</span></div>';
  $out .= '<div class="mb-grid">';

  // 1. Profil
  $out .= '<div class="mb-panel mb-panel-profile"><h4>Wo ist die Mitarbeit stark?</h4>';
  $out .= '<div class="mb-scale" aria-hidden="true"><span>schwach</span><span>0</span><span>stark</span></div>';
  foreach($profile['areas'] as $row) $out .= participation_profile_bar_html($row);
  if(!empty($profile['criteria'])){
    $out .= '<h5>Häufigste Kriterien</h5>';
    foreach($profile['criteria'] as $row) $out .= participation_profile_bar_html($row);
  }
  if((int)$profile['untagged'] > 0){
    $out .= '<p class="mb-foot">'.(int)$profile['untagged'].' von '.(int)$profile['n'].' Einträgen ohne Beobachtungsbereich.</p>';
  }
  $out .= '</div>';

  // 2. Plausibilität
  $out .= '<div class="mb-panel mb-panel-check"><h4>Passt der Vorschlag?</h4>';
  if(!$pl['has_proposal']){
    $out .= '<p class="mb-foot" style="margin-top:0">Noch kein MA-Vorschlag – die Prüfung folgt, sobald genug Einträge vorliegen.</p>';
  } else {
    $value = (string)($proposal['short'] ?? '');
    if($pl['ok']){
      $out .= '<div class="mb-hint" data-tone="ok"><span class="mb-hint-icon" aria-hidden="true">✓</span><span>'.($value !== '' ? 'Der Vorschlag „'.h($value).'“ passt' : 'Der Vorschlag passt').' zum Profil. Keine Auffälligkeiten.</span></div>';
    }
    foreach($pl['hints'] as $hint){
      $icon = $hint['tone'] === 'warning' ? '!' : 'i';
      $out .= '<div class="mb-hint" data-tone="'.h((string)$hint['tone']).'"><span class="mb-hint-icon" aria-hidden="true">'.$icon.'</span><span>'.h((string)$hint['text']).'</span></div>';
    }
  }
  $out .= '</div>';

  // 3. Grundlage
  $out .= '<div class="mb-panel mb-panel-basis"><h4>Wie breit ist die Grundlage?</h4><dl class="mb-dims">';
  foreach($cov['dims'] as $d){
    $state = !$d['known'] ? 'unknown' : ($d['good'] ? 'good' : 'narrow');
    $out .= '<div data-state="'.h($state).'"><dt>'.h((string)$d['label']).'</dt><dd>'.h((string)$d['value']).'</dd></div>';
  }
  $out .= '</dl>';
  if($cov['todo']){
    $out .= '<h5>Für die nächsten Stunden</h5><ul class="mb-todo">';
    foreach($cov['todo'] as $t) $out .= '<li>'.h((string)$t).'</li>';
    $out .= '</ul>';
  }
  $out .= '</div>';

  $out .= '</div></section>';
  return $out;
}
