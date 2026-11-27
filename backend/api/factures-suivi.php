<?php
// GET factures-suivi.php?periode=semaine|mois : suivi de la facturation (service facturation et direction, lecture seule).
//   « semaine » : cette semaine (lundi → dimanche) comparée à la précédente ; « mois » : ce mois comparé au mois dernier.
// Facturé = factures émises sur la période (date d'émission). Encaissé = paiements reçus sur la période (date du paiement).
// Reste à payer et état des factures = factures émises sur la période, selon ce qui a été payé à ce jour.
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';

exiger_methode('GET');
exiger_connexion(['facturation', 'direction']);

$mois = ($_GET['periode'] ?? 'semaine') === 'mois';
$base = new DateTime('today');
if ($mois) {
    $debut = (clone $base)->modify('first day of this month'); $fin = (clone $base)->modify('last day of this month');
    $pdeb = (clone $debut)->modify('first day of last month'); $pfin = (clone $debut)->modify('-1 day');
} else {
    $debut = (clone $base)->modify('monday this week'); $fin = (clone $debut)->modify('+6 days');
    $pdeb = (clone $debut)->modify('-7 days'); $pfin = (clone $debut)->modify('-1 day');
}

function lignes_sql(string $sql, array $p = []): array { $st = db()->prepare($sql); $st->execute($p); return $st->fetchAll(); }

// Chiffres d'une période.
function resume_periode(string $du, string $au): array {
    $facture = 0.0; $reste = 0.0; $part_org = 0.0; $n = 0; $impayees = 0; $par_jour = [];
    $etat = ['payees' => 0, 'partielles' => 0, 'impayees' => 0];
    foreach (lignes_sql('SELECT f.date_emission, f.montant_total, f.part_organisme, COALESCE((SELECT SUM(p.montant) FROM paiement p WHERE p.id_facture = f.id_facture), 0) AS paye
                         FROM facture f WHERE f.date_emission BETWEEN ? AND ?', [$du, $au]) as $f) {
        $total = (float)$f['montant_total']; $paye = (float)$f['paye']; $n++;
        $facture += $total; $part_org += (float)$f['part_organisme']; $reste += max(0, $total - $paye);
        $j = substr($f['date_emission'], 0, 10); $par_jour[$j] = ($par_jour[$j] ?? 0) + $total;
        if ($paye >= $total - 0.005) $etat['payees']++;
        elseif ($paye > 0.005) { $etat['partielles']++; $impayees++; }
        else { $etat['impayees']++; $impayees++; }
    }
    $encaisse = 0.0; $modes = ['espece' => 0.0, 'banque' => 0.0, 'operateur' => 0.0];
    foreach (lignes_sql('SELECT montant, mode FROM paiement WHERE date_paiement BETWEEN ? AND ?', [$du, $au]) as $p) {
        $encaisse += (float)$p['montant']; if (isset($modes[$p['mode']])) $modes[$p['mode']] += (float)$p['montant'];
    }
    return ['facture' => round($facture, 2), 'encaisse' => round($encaisse, 2), 'reste' => round($reste, 2), 'nb_factures' => $n, 'impayees' => $impayees,
            'part_organismes' => round($part_org, 2), 'part_beneficiaires' => round($facture - $part_org, 2),
            'par_mode' => array_map(function ($x) { return round($x, 2); }, $modes), 'etat' => $etat, 'par_jour' => $par_jour];
}

$actuel = resume_periode($debut->format('Y-m-d'), $fin->format('Y-m-d'));
$precedent = resume_periode($pdeb->format('Y-m-d'), $pfin->format('Y-m-d'));

// Barres jour par jour : la période en cours face à la précédente (jour n contre jour n).
$noms = ['Lun', 'Mar', 'Mer', 'Jeu', 'Ven', 'Sam', 'Dim'];
$nb = (int)$debut->diff($fin)->days + 1; $nbp = (int)$pdeb->diff($pfin)->days + 1; $jours = [];
for ($i = 0; $i < $nb; $i++) {
    $d = (clone $debut)->modify("+$i days")->format('Y-m-d'); $dp = (clone $pdeb)->modify("+$i days")->format('Y-m-d');
    $jours[] = ['libelle' => $mois ? (string)($i + 1) : $noms[$i], 'actuel' => round($actuel['par_jour'][$d] ?? 0, 2), 'precedent' => $i < $nbp ? round($precedent['par_jour'][$dp] ?? 0, 2) : null];
}

// Évolution : 8 dernières semaines, ou 6 derniers mois.
$mois_noms = ['janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];
$cases = [];
if ($mois) { $d = (clone $debut)->modify('-5 months'); for ($i = 0; $i < 6; $i++) { $cases[$d->format('Y-m')] = [$mois_noms[(int)$d->format('n') - 1], 0.0, 0.0]; $d->modify('+1 month'); } $depart = (clone $debut)->modify('-5 months'); }
else { $d = (clone $debut)->modify('-49 days'); for ($i = 0; $i < 8; $i++) { $cases[$d->format('Y-m-d')] = [$d->format('d/m'), 0.0, 0.0]; $d->modify('+7 days'); } $depart = (clone $debut)->modify('-49 days'); }
function cle_case(string $date, bool $mois): string { if ($mois) return substr($date, 0, 7); $x = new DateTime($date); return $x->modify('monday this week')->format('Y-m-d'); }
foreach (lignes_sql('SELECT date_emission AS d, montant_total AS m FROM facture WHERE date_emission BETWEEN ? AND ?', [$depart->format('Y-m-d'), $fin->format('Y-m-d')]) as $l) { $k = cle_case(substr($l['d'], 0, 10), $mois); if (isset($cases[$k])) $cases[$k][1] += (float)$l['m']; }
foreach (lignes_sql('SELECT date_paiement AS d, montant AS m FROM paiement WHERE date_paiement BETWEEN ? AND ?', [$depart->format('Y-m-d'), $fin->format('Y-m-d')]) as $l) { $k = cle_case(substr($l['d'], 0, 10), $mois); if (isset($cases[$k])) $cases[$k][2] += (float)$l['m']; }
$evolution = ['libelles' => [], 'facture' => [], 'encaisse' => []];
foreach ($cases as $c) { $evolution['libelles'][] = $c[0]; $evolution['facture'][] = round($c[1], 2); $evolution['encaisse'][] = round($c[2], 2); }

unset($actuel['par_jour'], $precedent['par_jour']);
json_out(200, ['ok' => true, 'periode' => $mois ? 'mois' : 'semaine', 'du' => $debut->format('Y-m-d'), 'au' => $fin->format('Y-m-d'),
    'du_precedent' => $pdeb->format('Y-m-d'), 'au_precedent' => $pfin->format('Y-m-d'), 'actuel' => $actuel, 'precedent' => $precedent, 'jours' => $jours, 'evolution' => $evolution]);
