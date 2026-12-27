<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * Routes API, consommées par le frontend Next.js (préfixe /api automatique).
 *
 * Toute route placée derrière le middleware "auth:sanctum" exige une
 * authentification valide (cookie de session en mode SPA, ou token Bearer
 * pour un client mobile/externe en V2) --- voir Mondelice_Phase2_Backend.tex.
 */

/**
 * Route de test : renvoie l'utilisateur actuellement authentifié.
 * Sert à vérifier que Sanctum fonctionne, avant de construire les
 * contrôleurs métier (inscription, connexion, puis modules applicatifs).
 *
 * @param Request $request La requête HTTP, dont le contexte d'authentification
 *                          a été résolu par le middleware auth:sanctum.
 * @return \App\Models\User|null L'utilisateur authentifié, au format JSON.
 */
Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    return $request->user();
});

/**
 * Inscription : crée un tenant + un utilisateur, puis connecte
 * immédiatement l'utilisateur. Endpoint public (pas de middleware auth).
 */
Route::post('/register', [\App\Http\Controllers\Auth\RegisteredUserController::class, 'store']);

/**
 * Connexion / déconnexion. "login" est public ; "logout" exige une session
 * active (middleware auth:sanctum).
 */
Route::post('/login', [\App\Http\Controllers\Auth\AuthenticatedSessionController::class, 'store']);
Route::middleware('auth:sanctum')->post('/logout', [\App\Http\Controllers\Auth\AuthenticatedSessionController::class, 'destroy']);

/**
 * Réinitialisation de mot de passe (« mot de passe oublié »). Les deux
 * routes sont publiques : la première est protégée par la réponse
 * générique (pas d'énumération de comptes, voir
 * PasswordResetLinkController) ; la seconde est protégée par la
 * possession du token reçu par email (pas par une session).
 */
Route::post('/forgot-password', [\App\Http\Controllers\Auth\PasswordResetLinkController::class, 'store']);
Route::post('/reset-password', [\App\Http\Controllers\Auth\NewPasswordController::class, 'store']);

/**
 * Authentification à deux facteurs (MFA, TOTP) --- tâche 2.15.
 *
 * Toutes ces routes exigent une session active (auth:sanctum) : le MFA
 * est une opération sur SON PROPRE compte, jamais sur celui d'un tiers.
 * Décision sécurité : obligatoire pour Direction/Administratif/Ressources
 * Humaines, recommandé pour Commercial/Conducteur travaux, non nécessaire
 * pour Salarié terrain (CONTEXTE_SECURITE_RGPD_IA.md, §1.2 point 1).
 */
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/2fa/enable', [\App\Http\Controllers\Auth\TwoFactorController::class, 'enable']);
    Route::post('/2fa/confirm', [\App\Http\Controllers\Auth\TwoFactorController::class, 'confirm']);
    Route::post('/2fa/disable', [\App\Http\Controllers\Auth\TwoFactorController::class, 'disable']);
});

/**
 * Vérification du code MFA au moment de la connexion --- tâche 2.15.
 *
 * Route PUBLIQUE volontairement (pas de middleware auth:sanctum) :
 * l'utilisateur n'est pas encore connecté à ce stade, par construction
 * (voir AuthenticatedSessionController::store() et
 * TwoFactorController::loginVerify()). La session existe déjà (posée par
 * /sanctum/csrf-cookie puis /api/login), c'est elle qui porte l'identifiant
 * en attente --- jamais Sanctum, qui exige justement une connexion déjà
 * terminée.
 */
Route::post('/2fa/login-verify', [\App\Http\Controllers\Auth\TwoFactorController::class, 'loginVerify']);

/**
 * Bibliotheque de prix (tache 3.3) : catalogue d'articles/ouvrages
 * reutilisable par les lignes de devis. Catalogue partage par tout le
 * tenant (filtrage tenant_id automatique via BelongsToTenant, voir
 * app/Models/ArticlePrix.php) -- pas de filtrage par utilisateur.
 */
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::apiResource('bibliotheque-prix', \App\Http\Controllers\ArticlePrixController::class)
        ->parameters(['bibliotheque-prix' => 'articlePrix']);
    Route::post('bibliotheque-prix/{articlePrix}/personnaliser', [\App\Http\Controllers\ArticlePrixController::class, 'personnaliser']);
    Route::post('bibliotheque-prix/{articlePrix}/publier', [\App\Http\Controllers\ArticlePrixController::class, 'publier']);
    Route::get('bibliotheque-prix/{articlePrix}/historique', [\App\Http\Controllers\ArticlePrixController::class, 'historique']);
    Route::prefix('bibliotheque-prix/{articlePrix}/composants')
        ->controller(\App\Http\Controllers\ArticleComposantController::class)
        ->group(function () {
            Route::get('/', 'index');
            Route::post('/', 'store');
            Route::put('/', 'remplacer');
            Route::put('ordre', 'reordonner');
            Route::put('{composant}', 'update')->whereNumber('composant');
            Route::delete('{composant}', 'destroy')->whereNumber('composant');
        });
});

/**
 * Contact / Client (tache 3.4) : racine du modele de donnees. Les
 * permissions (contacts.*) sont appliquees par le controleur lui-meme
 * (interface HasMiddleware), pas ici.
 */
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::apiResource('clients', \App\Http\Controllers\ClientController::class);
    Route::apiResource('contacts', \App\Http\Controllers\ContactController::class);
    Route::post('clients/{client}/contacts', [\App\Http\Controllers\ClientContactController::class, 'store']);
    Route::delete('clients/{client}/contacts/{contact}', [\App\Http\Controllers\ClientContactController::class, 'destroy']);
});

/**
 * Reglages de l'entreprise (tache 3.4 bis). Permission parametres.gerer
 * appliquee par le controleur (HasMiddleware).
 */
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::get('parametres', [\App\Http\Controllers\ParametreController::class, 'index']);
    Route::put('parametres/{cle}', [\App\Http\Controllers\ParametreController::class, 'update']);
    Route::get('parametres/seuils', [\App\Http\Controllers\SeuilTarifaireController::class, 'index']);
    Route::get('parametres/seuils/historique', [\App\Http\Controllers\SeuilTarifaireController::class, 'historique']);
    Route::put('parametres/seuils/{type}', [\App\Http\Controllers\SeuilTarifaireController::class, 'update']);
});

/**
 * Adresses des clients et controle des doublons (module Clients / CRM,
 * lot O0). Permissions appliquees par les controleurs (HasMiddleware).
 */
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::get('clients/{client}/adresses', [\App\Http\Controllers\AdresseController::class, 'index']);
    Route::post('clients/{client}/adresses', [\App\Http\Controllers\AdresseController::class, 'store']);
    Route::put('adresses/{adresse}', [\App\Http\Controllers\AdresseController::class, 'update']);
    Route::delete('adresses/{adresse}', [\App\Http\Controllers\AdresseController::class, 'destroy']);
    Route::get('doublons/clients', \App\Http\Controllers\DoublonClientController::class);
});

/**
 * Reglages du pipeline commercial (module Clients / CRM, lot O1) :
 * etapes, sources, motifs. Permissions appliquees par les controleurs.
 */
Route::middleware(['auth:sanctum', 'require.mfa'])->prefix('pipeline')->group(function () {
    Route::get('etapes', [\App\Http\Controllers\EtapePipelineController::class, 'index']);
    Route::put('etapes/{etape}', [\App\Http\Controllers\EtapePipelineController::class, 'update'])->whereNumber('etape');
    Route::apiResource('sources', \App\Http\Controllers\SourceController::class)->except(['show']);
    Route::apiResource('motifs', \App\Http\Controllers\MotifController::class)->except(['show']);
});

/**
 * Affaires du pipeline commercial (module Clients / CRM, lot O2).
 * Permissions appliquees par le controleur.
 */
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::apiResource('opportunites', \App\Http\Controllers\OpportuniteController::class)
        ->parameters(['opportunites' => 'opportunite'])
        ->whereNumber('opportunite');
    Route::post('opportunites/{opportunite}/etape', [\App\Http\Controllers\OpportuniteController::class, 'changerEtape'])
        ->whereNumber('opportunite');
});

/**
 * Vue Pipeline (Kanban) : affaires groupees par etape (module Clients / CRM, lot O3).
 */
Route::middleware(['auth:sanctum', 'require.mfa'])->get('pipeline/kanban', [\App\Http\Controllers\PipelineController::class, 'kanban']);

/**
 * Devis, lots et lignes (module Devis, lot D1).
 * Permissions appliquees par les controleurs.
 */
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::apiResource('devis', \App\Http\Controllers\DevisController::class)
        ->parameters(['devis' => 'devis'])
        ->whereNumber('devis');
    Route::post('devis/{devis}/lots', [\App\Http\Controllers\LotDevisController::class, 'store'])->whereNumber('devis');
    Route::put('lots-devis/{lot}', [\App\Http\Controllers\LotDevisController::class, 'update'])->whereNumber('lot');
    Route::delete('lots-devis/{lot}', [\App\Http\Controllers\LotDevisController::class, 'destroy'])->whereNumber('lot');
    Route::post('devis/{devis}/lignes', [\App\Http\Controllers\LigneDevisController::class, 'store'])->whereNumber('devis');
    Route::put('lignes-devis/{ligne}', [\App\Http\Controllers\LigneDevisController::class, 'update'])->whereNumber('ligne');
    Route::delete('lignes-devis/{ligne}', [\App\Http\Controllers\LigneDevisController::class, 'destroy'])->whereNumber('ligne');
});

/**
 * Envoi et statut du devis (module Devis, lot D2).
 * Permissions appliquees par le controleur.
 */
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::post('devis/{devis}/envoyer', [\App\Http\Controllers\DevisStatutController::class, 'envoyer'])->whereNumber('devis');
    Route::post('devis/{devis}/statut', [\App\Http\Controllers\DevisStatutController::class, 'changer'])->whereNumber('devis');
});

/**
 * Ligne de devis depuis la bibliotheque de prix (module Devis, lot D3).
 * Permissions appliquees par le controleur.
 */
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::post('devis/{devis}/lignes/depuis-article', [\App\Http\Controllers\LigneDevisArticleController::class, 'store'])->whereNumber('devis');
});

/**
 * Remises par lot et globales du devis (module Devis, lot D4a).
 * Permissions appliquees par le controleur.
 */
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::post('devis/{devis}/remises', [\App\Http\Controllers\RemiseDevisController::class, 'store'])->whereNumber('devis');
    Route::put('remises-devis/{remise}', [\App\Http\Controllers\RemiseDevisController::class, 'update'])->whereNumber('remise');
    Route::delete('remises-devis/{remise}', [\App\Http\Controllers\RemiseDevisController::class, 'destroy'])->whereNumber('remise');
});

// Lot D4b (2e partie) : alertes de seuil et alertes à l'écran.
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::get('alertes-seuils', [\App\Http\Controllers\AlerteSeuilController::class, 'index']);
    Route::get('notifications', [\App\Http\Controllers\NotificationController::class, 'index']);
    Route::post('notifications/{notification}/lue', [\App\Http\Controllers\NotificationController::class, 'lue'])->whereUuid('notification');
});

// Lot D4c : dérogations aux seuils du devis.
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::get('devis/{devis}/derogations', [\App\Http\Controllers\DerogationDevisController::class, 'duDevis'])->whereNumber('devis');
    Route::post('devis/{devis}/derogations', [\App\Http\Controllers\DerogationDevisController::class, 'store'])->whereNumber('devis');
    Route::get('derogations-devis', [\App\Http\Controllers\DerogationDevisController::class, 'index']);
    Route::post('derogations-devis/{derogation}/accepter', [\App\Http\Controllers\DerogationDevisController::class, 'accepter'])->whereNumber('derogation');
    Route::post('derogations-devis/{derogation}/refuser', [\App\Http\Controllers\DerogationDevisController::class, 'refuser'])->whereNumber('derogation');
    Route::post('derogations-devis/{derogation}/annuler', [\App\Http\Controllers\DerogationDevisController::class, 'annuler'])->whereNumber('derogation');
});

// Lot D5 : avenants d'un devis accepté.
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::post('devis/{devis}/avenants', [\App\Http\Controllers\AvenantDevisController::class, 'store'])->whereNumber('devis');
});

// Lot « paramètres du devis » (1re partie).
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::get('devis/{devis}/parametres', [\App\Http\Controllers\ParametresDevisController::class, 'show'])->whereNumber('devis');
    Route::put('devis/{devis}/parametres', [\App\Http\Controllers\ParametresDevisController::class, 'update'])->whereNumber('devis');
});

// Lot « paramètres du devis » (2e partie) : recalcul et TVA.
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::post('devis/{devis}/recalculer', [\App\Http\Controllers\RecalculDevisController::class, 'recalculer'])->whereNumber('devis');
    Route::post('devis/{devis}/parametres/appliquer-tva', [\App\Http\Controllers\RecalculDevisController::class, 'appliquerTva'])->whereNumber('devis');
});

// Tâche 3.6 bis, lot F1 : fournisseurs et Base de fournitures.
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::get('fournisseurs', [\App\Http\Controllers\FournisseurController::class, 'index']);
    Route::post('fournisseurs', [\App\Http\Controllers\FournisseurController::class, 'store']);
    Route::get('fournisseurs/{fournisseur}', [\App\Http\Controllers\FournisseurController::class, 'show'])->whereNumber('fournisseur');
    Route::put('fournisseurs/{fournisseur}', [\App\Http\Controllers\FournisseurController::class, 'update'])->whereNumber('fournisseur');
    Route::delete('fournisseurs/{fournisseur}', [\App\Http\Controllers\FournisseurController::class, 'destroy'])->whereNumber('fournisseur');

    Route::get('fournitures', [\App\Http\Controllers\FournitureController::class, 'index']);
    Route::post('fournitures', [\App\Http\Controllers\FournitureController::class, 'store']);
    Route::get('fournitures/{fourniture}', [\App\Http\Controllers\FournitureController::class, 'show'])->whereNumber('fourniture');
    Route::put('fournitures/{fourniture}', [\App\Http\Controllers\FournitureController::class, 'update'])->whereNumber('fourniture');
    Route::delete('fournitures/{fourniture}', [\App\Http\Controllers\FournitureController::class, 'destroy'])->whereNumber('fourniture');
});

// Tâche 3.6 bis, lot F3a : import des catalogues des fournisseurs (analyse).
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::get('imports-fournitures', [\App\Http\Controllers\ImportFournituresController::class, 'index']);
    Route::post('imports-fournitures', [\App\Http\Controllers\ImportFournituresController::class, 'store']);
    Route::get('imports-fournitures/{import}', [\App\Http\Controllers\ImportFournituresController::class, 'show'])->whereNumber('import');
    Route::put('imports-fournitures/{import}/correspondance', [\App\Http\Controllers\ImportFournituresController::class, 'correspondance'])->whereNumber('import');
    Route::get('imports-fournitures/{import}/lignes', [\App\Http\Controllers\ImportFournituresController::class, 'lignes'])->whereNumber('import');
    Route::delete('imports-fournitures/{import}', [\App\Http\Controllers\ImportFournituresController::class, 'destroy'])->whereNumber('import');
});

// Tâche 3.6 bis, lot F3b : choix des lignes, application des imports, export des fournitures.
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::put('imports-fournitures/{import}/retenues', [\App\Http\Controllers\ImportFournituresApplicationController::class, 'retenirPlusieurs'])->whereNumber('import');
    Route::put('imports-fournitures/{import}/lignes/{ligne}', [\App\Http\Controllers\ImportFournituresApplicationController::class, 'retenir'])->whereNumber('import')->whereNumber('ligne');
    Route::post('imports-fournitures/{import}/appliquer', [\App\Http\Controllers\ImportFournituresApplicationController::class, 'appliquer'])->whereNumber('import');
    Route::get('fournitures/export', \App\Http\Controllers\ExportFournituresController::class);
});

// Tâche 3.6 bis, lot F3c : relire un import avec une autre feuille ou une autre ligne d'en-tête.
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::put('imports-fournitures/{import}/lecture', [\App\Http\Controllers\ImportFournituresController::class, 'lecture'])->whereNumber('import');
});

// Tâche 3.6 bis, lot F4c : niveau de prestation d'une ligne de devis déjà écrite.
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::put('lignes-devis/{ligne}/niveau-prestation', [\App\Http\Controllers\NiveauLigneDevisController::class, 'update'])->whereNumber('ligne');
});

// Module Devis, lot V1 : nouvelle version d'un devis.
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::post('devis/{devis}/versions', [\App\Http\Controllers\VersionDevisController::class, 'store'])->whereNumber('devis');
});

// Module Devis, lot V2 : comparatif entre versions et duplication d'un devis.
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::get('devis/{devis}/comparer/{autre}', [\App\Http\Controllers\ComparaisonDevisController::class, 'show'])->whereNumber('devis')->whereNumber('autre');
    Route::post('devis/{devis}/dupliquer', [\App\Http\Controllers\DuplicationDevisController::class, 'store'])->whereNumber('devis');
});

// Tâche 3.7, lot A : le commercial note une relance faite auprès du client.
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::post('devis/{devis}/relancer', [\App\Http\Controllers\RelanceDevisController::class, 'store'])->whereNumber('devis');
});

/**
 * Lot P1 : profil de l'entreprise (coordonnées, mentions légales, assurances,
 * conditions de règlement). Lecture pour tout utilisateur connecté ;
 * écriture avec parametres.gerer (contrôlée dans les contrôleurs).
 */
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::get('entreprise', [\App\Http\Controllers\EntrepriseController::class, 'show']);
    Route::put('entreprise', [\App\Http\Controllers\EntrepriseController::class, 'update']);
    Route::put('entreprise/conditions-reglement', [\App\Http\Controllers\EntrepriseController::class, 'conditions']);
    Route::post('entreprise/assurances', [\App\Http\Controllers\AssuranceController::class, 'store']);
    Route::put('entreprise/assurances/{assurance}', [\App\Http\Controllers\AssuranceController::class, 'update'])->whereNumber('assurance');
    Route::delete('entreprise/assurances/{assurance}', [\App\Http\Controllers\AssuranceController::class, 'destroy'])->whereNumber('assurance');
});

/**
 * Lot P2 : PDF du devis (devis.voir, contrôlée dans le contrôleur) et logo de
 * l'entreprise (lecture pour tout utilisateur connecté ; envoi et suppression
 * avec parametres.gerer, contrôlée dans le contrôleur).
 */
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::get('devis/{devis}/pdf', [\App\Http\Controllers\DevisPdfController::class, 'show'])->whereNumber('devis');
    Route::get('entreprise/logo', [\App\Http\Controllers\LogoEntrepriseController::class, 'show']);
    Route::post('entreprise/logo', [\App\Http\Controllers\LogoEntrepriseController::class, 'store']);
    Route::delete('entreprise/logo', [\App\Http\Controllers\LogoEntrepriseController::class, 'destroy']);
});

/**
 * Lot P3a : blocs de texte et labels de l'entreprise (lecture pour tout
 * utilisateur connecté ; écriture avec parametres.gerer, contrôlée dans les
 * contrôleurs) et textes d'un devis (devis.modifier).
 */
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::get('entreprise/blocs-texte', [\App\Http\Controllers\BlocTexteController::class, 'show']);
    Route::put('entreprise/blocs-texte', [\App\Http\Controllers\BlocTexteController::class, 'update']);
    Route::get('entreprise/labels', [\App\Http\Controllers\LabelController::class, 'index']);
    Route::post('entreprise/labels', [\App\Http\Controllers\LabelController::class, 'store']);
    Route::put('entreprise/labels/{label}', [\App\Http\Controllers\LabelController::class, 'update'])->whereNumber('label');
    Route::delete('entreprise/labels/{label}', [\App\Http\Controllers\LabelController::class, 'destroy'])->whereNumber('label');
    Route::get('entreprise/labels/{label}/visuel', [\App\Http\Controllers\LabelController::class, 'visuel'])->whereNumber('label');
    Route::post('entreprise/labels/{label}/visuel', [\App\Http\Controllers\LabelController::class, 'envoyerVisuel'])->whereNumber('label');
    Route::put('devis/{devis}/textes', [\App\Http\Controllers\DevisTextesController::class, 'update'])->whereNumber('devis');
});

/**
 * Lot P3b : conditions générales de l'entreprise (lecture pour tout
 * utilisateur connecté ; écriture avec parametres.gerer, contrôlée dans le
 * contrôleur).
 */
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::get('entreprise/cgv', [\App\Http\Controllers\CgvController::class, 'show']);
    Route::put('entreprise/cgv', [\App\Http\Controllers\CgvController::class, 'update']);
    Route::post('entreprise/cgv/modele', [\App\Http\Controllers\CgvController::class, 'modele']);
    Route::post('entreprise/cgv/validation', [\App\Http\Controllers\CgvController::class, 'valider']);
    Route::delete('entreprise/cgv/validation', [\App\Http\Controllers\CgvController::class, 'retirerValidation']);
    Route::get('entreprise/cgv/versions', [\App\Http\Controllers\CgvController::class, 'versions']);
    Route::get('entreprise/cgv/versions/{version}', [\App\Http\Controllers\CgvController::class, 'version'])->whereNumber('version');
});

/**
 * Lot P4 : contrôles avant envoi et documents figés d'un devis (devis.voir,
 * contrôlée dans le contrôleur). L'envoi lui-même reste POST devis/{devis}/envoyer.
 */
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::get('devis/{devis}/controles', [\App\Http\Controllers\DevisControlesController::class, 'show'])->whereNumber('devis');
    Route::get('devis/{devis}/envois', [\App\Http\Controllers\DevisControlesController::class, 'envois'])->whereNumber('devis');
});

/**
 * Tâche 3.7, lot B1 : suivi des envois d'un devis (devis.voir) et renvoi
 * (devis.envoyer), contrôlées dans le contrôleur.
 */
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::get('devis/{devis}/suivi', [\App\Http\Controllers\DevisSuiviController::class, 'show'])->whereNumber('devis');
    Route::post('devis/{devis}/renvoyer', [\App\Http\Controllers\DevisSuiviController::class, 'renvoyer'])->whereNumber('devis');
});

/**
 * Tâche 3.8, lot C1 : chantiers. Les permissions chantiers.voir, chantiers.creer,
 * chantiers.modifier et chantiers.supprimer sont contrôlées dans le contrôleur.
 */
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::get('chantiers', [\App\Http\Controllers\ChantierController::class, 'index']);
    Route::post('chantiers', [\App\Http\Controllers\ChantierController::class, 'store']);
    Route::get('chantiers/{chantier}', [\App\Http\Controllers\ChantierController::class, 'show'])->whereNumber('chantier');
    Route::put('chantiers/{chantier}', [\App\Http\Controllers\ChantierController::class, 'update'])->whereNumber('chantier');
    Route::delete('chantiers/{chantier}', [\App\Http\Controllers\ChantierController::class, 'destroy'])->whereNumber('chantier');
});

/**
 * Tâche 3.8, lot C2 : statuts d'un chantier et levée des réserves
 * (chantiers.modifier, contrôlée dans le contrôleur).
 */
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::post('chantiers/{chantier}/statut', [\App\Http\Controllers\ChantierStatutController::class, 'changer'])->whereNumber('chantier');
    Route::post('chantiers/{chantier}/reserves/levee', [\App\Http\Controllers\ChantierStatutController::class, 'leverReserves'])->whereNumber('chantier');
    // Lot C2 bis : correction d'une réception enregistrée.
    Route::put('chantiers/{chantier}/reception', [\App\Http\Controllers\ChantierStatutController::class, 'corrigerReception'])->whereNumber('chantier');
});

/**
 * Tâche 3.10, lot A1 : commandes fournisseur et leurs lignes. Les permissions
 * commandes_fournisseur.voir, .creer, .modifier et .supprimer sont contrôlées
 * dans les contrôleurs.
 */
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::get('commandes-fournisseur', [\App\Http\Controllers\CommandeFournisseurController::class, 'index']);
    Route::post('commandes-fournisseur', [\App\Http\Controllers\CommandeFournisseurController::class, 'store']);
    Route::get('commandes-fournisseur/{commande}', [\App\Http\Controllers\CommandeFournisseurController::class, 'show'])->whereNumber('commande');
    Route::put('commandes-fournisseur/{commande}', [\App\Http\Controllers\CommandeFournisseurController::class, 'update'])->whereNumber('commande');
    Route::delete('commandes-fournisseur/{commande}', [\App\Http\Controllers\CommandeFournisseurController::class, 'destroy'])->whereNumber('commande');
    Route::post('commandes-fournisseur/{commande}/lignes', [\App\Http\Controllers\CommandeFournisseurLigneController::class, 'store'])->whereNumber('commande');
    Route::put('commandes-fournisseur/{commande}/lignes/{ligne}', [\App\Http\Controllers\CommandeFournisseurLigneController::class, 'update'])->whereNumber('commande')->whereNumber('ligne');
    Route::delete('commandes-fournisseur/{commande}/lignes/{ligne}', [\App\Http\Controllers\CommandeFournisseurLigneController::class, 'destroy'])->whereNumber('commande')->whereNumber('ligne');
});

/**
 * Tâche 3.10, lot A2 : statuts et réceptions d'une commande fournisseur
 * (commandes_fournisseur.modifier, contrôlée dans le contrôleur).
 */
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::post('commandes-fournisseur/{commande}/commander', [\App\Http\Controllers\CommandeFournisseurCycleController::class, 'commander'])->whereNumber('commande');
    Route::post('commandes-fournisseur/{commande}/rouvrir', [\App\Http\Controllers\CommandeFournisseurCycleController::class, 'rouvrir'])->whereNumber('commande');
    Route::post('commandes-fournisseur/{commande}/annuler', [\App\Http\Controllers\CommandeFournisseurCycleController::class, 'annuler'])->whereNumber('commande');
    Route::post('commandes-fournisseur/{commande}/receptions', [\App\Http\Controllers\CommandeFournisseurCycleController::class, 'recevoir'])->whereNumber('commande');
    Route::post('commandes-fournisseur/{commande}/receptions/{reception}/annuler', [\App\Http\Controllers\CommandeFournisseurCycleController::class, 'annulerReception'])->whereNumber('commande')->whereNumber('reception');
    Route::post('commandes-fournisseur/{commande}/reliquat/solder', [\App\Http\Controllers\CommandeFournisseurCycleController::class, 'solderReliquat'])->whereNumber('commande');
});

/**
 * Tâche 3.10, lot A3 : besoins en fournitures d'un chantier, et commandes
 * préparées depuis ces besoins. Les permissions chantiers.voir,
 * commandes_fournisseur.voir et commandes_fournisseur.creer sont contrôlées
 * dans le contrôleur.
 */
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::get('chantiers/{chantier}/besoins-fournitures', [\App\Http\Controllers\BesoinsChantierController::class, 'index'])->whereNumber('chantier');
    Route::post('chantiers/{chantier}/commandes-depuis-besoins', [\App\Http\Controllers\BesoinsChantierController::class, 'commander'])->whereNumber('chantier');
});

/**
 * Tâche 3.10, lot A4 : le stock des fournitures. Lire demande stock.voir ;
 * enregistrer un mouvement demande stock.gerer (contrôlées dans le
 * contrôleur). Un mouvement ne se modifie pas et ne s'efface pas.
 */
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::get('stock', [\App\Http\Controllers\StockController::class, 'index']);
    Route::get('stock/mouvements', [\App\Http\Controllers\StockController::class, 'mouvements']);
    Route::post('stock/mouvements', [\App\Http\Controllers\StockController::class, 'store']);
    Route::get('stock/{fourniture}', [\App\Http\Controllers\StockController::class, 'show'])->whereNumber('fourniture');
});

/**
 * Tâche 3.10, lot A5 : l'outillage. Les droits ne sont pas des permissions :
 * la Direction règle, rôle par rôle, qui voit et qui gère (DroitsOutillage,
 * contrôlé dans le contrôleur).
 */
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::get('outils', [\App\Http\Controllers\OutilController::class, 'index']);
    Route::post('outils', [\App\Http\Controllers\OutilController::class, 'store']);
    Route::get('outils/proposition', [\App\Http\Controllers\OutilController::class, 'proposition']);
    Route::get('outils/{outil}', [\App\Http\Controllers\OutilController::class, 'show'])->whereNumber('outil');
    Route::put('outils/{outil}', [\App\Http\Controllers\OutilController::class, 'update'])->whereNumber('outil');
    Route::delete('outils/{outil}', [\App\Http\Controllers\OutilController::class, 'destroy'])->whereNumber('outil');
    Route::post('outils/{outil}/evenements', [\App\Http\Controllers\OutilController::class, 'evenement'])->whereNumber('outil');
});

/**
 * Tâche 3.11, lot PL1 : le planning des interventions. Permissions
 * planning.voir, planning.creer, planning.modifier et planning.supprimer
 * (contrôlées dans le contrôleur). Celui qui voit le planning sans voir les
 * chantiers (le Salarié terrain) ne voit que ses propres interventions.
 */
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::get('planning', [\App\Http\Controllers\InterventionController::class, 'index']);
    Route::post('interventions', [\App\Http\Controllers\InterventionController::class, 'store']);
    Route::get('interventions/{intervention}', [\App\Http\Controllers\InterventionController::class, 'show'])->whereNumber('intervention');
    Route::put('interventions/{intervention}', [\App\Http\Controllers\InterventionController::class, 'update'])->whereNumber('intervention');
    Route::delete('interventions/{intervention}', [\App\Http\Controllers\InterventionController::class, 'destroy'])->whereNumber('intervention');
    Route::post('interventions/{intervention}/annuler', [\App\Http\Controllers\InterventionController::class, 'annuler'])->whereNumber('intervention');
    Route::post('interventions/{intervention}/realiser', [\App\Http\Controllers\InterventionController::class, 'realiser'])->whereNumber('intervention');
});

/**
 * Tâche 3.11, lot PL2 : les demandes de congés. Poser un congé ne demande
 * aucune permission ; décider demande conges.valider (contrôlée dans le
 * contrôleur). Les absences ne disent que « absent », sans le type du congé.
 */
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::get('absences', [\App\Http\Controllers\CongeController::class, 'absences']);
    Route::get('conges', [\App\Http\Controllers\CongeController::class, 'index']);
    Route::post('conges', [\App\Http\Controllers\CongeController::class, 'store']);
    Route::get('conges/{conge}', [\App\Http\Controllers\CongeController::class, 'show'])->whereNumber('conge');
    Route::post('conges/{conge}/valider', [\App\Http\Controllers\CongeController::class, 'valider'])->whereNumber('conge');
    Route::post('conges/{conge}/refuser', [\App\Http\Controllers\CongeController::class, 'refuser'])->whereNumber('conge');
    Route::post('conges/{conge}/annuler', [\App\Http\Controllers\CongeController::class, 'annuler'])->whereNumber('conge');
    Route::post('conges/{conge}/annulation', [\App\Http\Controllers\CongeController::class, 'annulation'])->whereNumber('conge');
});

/**
 * Tâche 3.12 : les pointages d'heures. Permissions pointages.voir,
 * pointages.creer, pointages.corriger, pointages.modifier (= corriger) et
 * pointages.supprimer (= annuler), contrôlées dans le contrôleur. Rien n'est
 * jamais modifié ni effacé : une correction crée un nouveau pointage.
 */
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::get('pointages', [\App\Http\Controllers\PointageController::class, 'index']);
    Route::get('pointages/chantiers', [\App\Http\Controllers\PointageController::class, 'chantiers']);
    Route::post('pointages', [\App\Http\Controllers\PointageController::class, 'store']);
    Route::get('pointages/{pointage}', [\App\Http\Controllers\PointageController::class, 'show'])->whereNumber('pointage');
    Route::post('pointages/{pointage}/corriger', [\App\Http\Controllers\PointageController::class, 'corriger'])->whereNumber('pointage');
    Route::post('pointages/{pointage}/annuler', [\App\Http\Controllers\PointageController::class, 'annuler'])->whereNumber('pointage');
});

/**
 * Tâche 3.13 : les situations de travaux. Permissions situations_travaux.voir,
 * .creer, .modifier (modifier, valider, annuler) et .supprimer, contrôlées
 * dans le contrôleur. Une situation validée est figée.
 */
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::get('chantiers/{chantier}/situations', [\App\Http\Controllers\SituationTravauxController::class, 'index'])->whereNumber('chantier');
    Route::post('chantiers/{chantier}/situations', [\App\Http\Controllers\SituationTravauxController::class, 'store'])->whereNumber('chantier');
    Route::get('situations/{situation}', [\App\Http\Controllers\SituationTravauxController::class, 'show'])->whereNumber('situation');
    Route::put('situations/{situation}', [\App\Http\Controllers\SituationTravauxController::class, 'update'])->whereNumber('situation');
    Route::delete('situations/{situation}', [\App\Http\Controllers\SituationTravauxController::class, 'destroy'])->whereNumber('situation');
    Route::post('situations/{situation}/valider', [\App\Http\Controllers\SituationTravauxController::class, 'valider'])->whereNumber('situation');
    Route::post('situations/{situation}/annuler', [\App\Http\Controllers\SituationTravauxController::class, 'annuler'])->whereNumber('situation');
});

/**
 * Tâche 3.14, lot A : les factures et les avoirs. Permissions factures.voir,
 * .creer, .modifier et .supprimer (un brouillon), .valider (valider, émettre
 * un avoir), contrôlées dans le contrôleur. Une facture émise est figée.
 */
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::get('factures', [\App\Http\Controllers\FactureController::class, 'index']);
    Route::get('chantiers/{chantier}/factures', [\App\Http\Controllers\FactureController::class, 'duChantier'])->whereNumber('chantier');
    Route::post('chantiers/{chantier}/factures', [\App\Http\Controllers\FactureController::class, 'store'])->whereNumber('chantier');
    Route::get('factures/{facture}', [\App\Http\Controllers\FactureController::class, 'show'])->whereNumber('facture');
    Route::put('factures/{facture}', [\App\Http\Controllers\FactureController::class, 'update'])->whereNumber('facture');
    Route::delete('factures/{facture}', [\App\Http\Controllers\FactureController::class, 'destroy'])->whereNumber('facture');
    Route::post('factures/{facture}/valider', [\App\Http\Controllers\FactureController::class, 'valider'])->whereNumber('facture');
    Route::post('factures/{facture}/avoir', [\App\Http\Controllers\FactureController::class, 'avoir'])->whereNumber('facture');
});

/**
 * Tâche 3.14, lot B : le règlement des factures (paiements et litige).
 * Permission factures.modifier, contrôlée dans le contrôleur. Chaque route
 * rend la fiche de la facture.
 */
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::post('factures/{facture}/paiements', [\App\Http\Controllers\ReglementController::class, 'payer'])->whereNumber('facture');
    Route::post('paiements/{paiement}/annuler', [\App\Http\Controllers\ReglementController::class, 'annulerPaiement'])->whereNumber('paiement');
    Route::post('factures/{facture}/litige', [\App\Http\Controllers\ReglementController::class, 'litige'])->whereNumber('facture');
    Route::post('factures/{facture}/litige/lever', [\App\Http\Controllers\ReglementController::class, 'leverLitige'])->whereNumber('facture');
});

/**
 * Tâche 3.14, lot C : la forme de la garantie sur un chantier (retenue ou
 * caution bancaire). Permission factures.modifier, contrôlée dans le contrôleur.
 */
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::put('chantiers/{chantier}/retenue-garantie', [\App\Http\Controllers\ReglementController::class, 'formeRetenue'])->whereNumber('chantier');
});

/**
 * Tâche 3.15, lot A : la libération de la retenue de garantie d'un chantier.
 * Permission factures.modifier, contrôlée dans le contrôleur.
 */
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::post('chantiers/{chantier}/retenue-garantie/liberer', [\App\Http\Controllers\RetenueGarantieController::class, 'liberer'])->whereNumber('chantier');
    Route::post('chantiers/{chantier}/retenue-garantie/liberer/annuler', [\App\Http\Controllers\RetenueGarantieController::class, 'annulerLiberation'])->whereNumber('chantier');
    Route::post('chantiers/{chantier}/retenue-garantie/opposition', [\App\Http\Controllers\RetenueGarantieController::class, 'opposition'])->whereNumber('chantier');
    Route::post('chantiers/{chantier}/retenue-garantie/opposition/lever', [\App\Http\Controllers\RetenueGarantieController::class, 'leverOpposition'])->whereNumber('chantier');
});

/**
 * Tâche 3.15, lot D : le fil du chantier, qui réunit le journal du chantier,
 * de ses situations et de ses factures. Permission chantiers.voir, contrôlée
 * dans le contrôleur ; chaque famille suit ensuite son propre droit de voir.
 */
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::get('chantiers/{chantier}/fil', [\App\Http\Controllers\FilChantierController::class, 'index'])->whereNumber('chantier');
});

/**
 * Tâche 3.14, lot D1 : le PDF de la facture. Permission factures.voir,
 * contrôlée dans le contrôleur. Un brouillon s'imprime avec la marque
 * « Brouillon », sans numéro.
 */
Route::middleware(['auth:sanctum', 'require.mfa'])->group(function () {
    Route::get('factures/{facture}/pdf', [\App\Http\Controllers\FacturePdfController::class, 'show'])->whereNumber('facture');
    // Lot D2 : l'état des règlements, un second document qui ne remplace pas la facture.
    Route::get('factures/{facture}/etat-reglements/pdf', [\App\Http\Controllers\FacturePdfController::class, 'etat'])->whereNumber('facture');
});
