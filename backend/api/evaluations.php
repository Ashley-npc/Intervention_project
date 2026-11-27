<?php
// Satisfaction des bénéficiaires (CDC 5.11) : une note de 1 à 5 par visite réalisée, avec un commentaire facultatif.
//   POST evaluations.php   {id_intervention, note, commentaire?}   bénéficiaire (ses visites) ou proche aidant autorisé « planning »
//   GET  evaluations.php?du=&au=&id_secteur=&id_intervenant=&note_max=&avec_commentaire=1&page=&taille=   avis reçus (coordinateur, direction, qualité)
// Règles : une seule note par visite, jamais modifiée ni supprimée ; la visite doit être réalisée.
// Les avis affichés ne nomment pas le bénéficiaire (minimisation des données). Une note de 2 ou moins prévient les coordinateurs.
require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/auth.php';
require __DIR__ . '/../includes/validation.php';
require __DIR__ . '/../includes/journal.php';
require __DIR__ . '/../includes/notifications.php';
require __DIR__ . '/../includes/pagination.php';

const COMMENTAIRE_MAX = 500;

$user = exiger_connexion(['beneficiaire', 'proche_aidant', 'coordinateur', 'direction', 'responsable_qualite']);

// Bénéficiaires dont la personne connectée peut noter les visites (mêmes droits que mon-espace.php : le planning).
function beneficiaires_notables(array $user): array {
    if ($user['role'] === 'beneficiaire') {
        $st = db()->prepare('SELECT id_beneficiaire FROM beneficiaire WHERE id_utilisateur = ? AND archive = 0');
        $st->execute([$user['id']]);
    } else {
        $st = db()->prepare("SELECT b.id_beneficiaire, l.autorisations FROM proche_aidant a
                             JOIN lien_beneficiaire_aidant l ON l.id_aidant = a.id_aidant
                             JOIN beneficiaire b ON b.id_beneficiaire = l.id_beneficiaire
                             WHERE a.id_utilisateur = ? AND a.actif = 1 AND b.archive = 0");
        $st->execute([$user['id']]);
        $ids = [];
        foreach ($st->fetchAll() as $l) if (in_array('planning', explode(',', (string)$l['autorisations']), true)) $ids[] = (int)$l['id_beneficiaire'];
        return $ids;
    }
    return array_map('intval', array_column($st->fetchAll(), 'id_beneficiaire'));
}

$methode = $_SERVER['REQUEST_METHOD'];
try { db()->query('SELECT id_intervention FROM evaluation LIMIT 1'); }
catch (Throwable $e) { json_out(503, ['ok' => false, 'message' => 'La notation n\'est pas encore installée : lancez ajout-satisfaction.sql.']); }

if ($methode === 'POST') {
    if (!in_array($user['role'], ['beneficiaire', 'proche_aidant'], true)) json_out(403, ['ok' => false, 'message' => 'Accès refusé.']);
    $d = corps_json();
    $id_i = (int)($d['id_intervention'] ?? 0);
    $note = $d['note'] ?? null;
    $texte = trim((string)($d['commentaire'] ?? ''));
    $erreurs = [];
    if (!is_int($note) && !(is_string($note) && ctype_digit($note))) $erreurs['note'] = 'Choisissez une note de 1 à 5.';
    elseif ((int)$note < 1 || (int)$note > 5) $erreurs['note'] = 'La note doit être comprise entre 1 et 5.';
    if (mb_strlen($texte) > COMMENTAIRE_MAX) $erreurs['commentaire'] = 'Le commentaire est trop long (' . COMMENTAIRE_MAX . ' caractères maximum).';
    if ($erreurs) json_out(422, ['ok' => false, 'message' => 'Certains champs sont à corriger.', 'erreurs' => $erreurs]);

    $st = db()->prepare('SELECT id_intervention, id_beneficiaire, id_intervenant, statut FROM intervention WHERE id_intervention = ?');
    $st->execute([$id_i]);
    $i = $st->fetch();
    if (!$i || !in_array((int)$i['id_beneficiaire'], beneficiaires_notables($user), true)) json_out(404, ['ok' => false, 'message' => 'Visite introuvable.']);
    if ($i['statut'] !== 'realisee') json_out(409, ['ok' => false, 'message' => 'Seule une visite réalisée peut être notée.']);
    $note = (int)$note;
    try {
        db()->prepare('INSERT INTO evaluation (date_evaluation, note, commentaire, id_intervenant, id_intervention, id_beneficiaire, id_auteur) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([date('Y-m-d'), $note, $texte !== '' ? $texte : null, $i['id_intervenant'], $id_i, $i['id_beneficiaire'], $user['id']]);
    } catch (PDOException $e) {
        if (est_doublon($e)) json_out(409, ['ok' => false, 'message' => 'Cette visite a déjà été notée.']);
        throw $e;
    }
    journaliser('creation', 'evaluation', 'note ' . $note . '/5 pour l\'intervention ' . $id_i);
    if ($note <= 2) notifier(utilisateurs_du_role(['coordinateur']), 'Note basse (' . $note . '/5) : ' . resume_intervention($id_i), $id_i);
    json_out(201, ['ok' => true]);
}

if ($methode !== 'GET') { header('Allow: GET, POST'); json_out(405, ['ok' => false, 'message' => 'Méthode non autorisée.']); }
if (!in_array($user['role'], ['coordinateur', 'direction', 'responsable_qualite'], true)) json_out(403, ['ok' => false, 'message' => 'Accès refusé.']);

$where = ['e.id_intervention IS NOT NULL']; $params = [];
$du = (string)($_GET['du'] ?? ''); $au = (string)($_GET['au'] ?? '');
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $du)) { $where[] = 'i.date >= ?'; $params[] = $du; }
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $au)) { $where[] = 'i.date <= ?'; $params[] = $au; }
if ((int)($_GET['id_secteur'] ?? 0) > 0) { $where[] = 'b.id_secteur = ?'; $params[] = (int)$_GET['id_secteur']; }
if ((int)($_GET['id_intervenant'] ?? 0) > 0) { $where[] = 'e.id_intervenant = ?'; $params[] = (int)$_GET['id_intervenant']; }
if ((int)($_GET['note_max'] ?? 0) > 0) { $where[] = 'e.note <= ?'; $params[] = (int)$_GET['note_max']; }
if (($_GET['avec_commentaire'] ?? '') === '1') $where[] = "e.commentaire IS NOT NULL AND e.commentaire <> ''";
[$page, $taille] = params_page(10);
$ordre = ordre_tri(['date' => 'i.date', 'note' => 'e.note', 'intervenant' => 'v.nom'], 'date', 'desc', 'e.id_evaluation DESC');
[$lignes, $meta] = lire_page(
    'e.id_evaluation AS id, e.note, e.commentaire, i.date, i.id_intervention, v.nom AS intervenant_nom, v.prenom AS intervenant_prenom',
    'FROM evaluation e JOIN intervention i ON i.id_intervention = e.id_intervention JOIN intervenant v ON v.id_intervenant = e.id_intervenant JOIN beneficiaire b ON b.id_beneficiaire = i.id_beneficiaire WHERE ' . implode(' AND ', $where),
    $params, $ordre, $page, $taille);
foreach ($lignes as &$l) { $l['id'] = (int)$l['id']; $l['note'] = (int)$l['note']; $l['id_intervention'] = (int)$l['id_intervention']; }
json_out(200, ['ok' => true, 'items' => $lignes, 'meta' => $meta]);
