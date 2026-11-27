<?php
session_start();
require_once 'config.php';

// Sécurité : si l'utilisateur n'est pas connecté
if (!isset($_SESSION['id_client'])) {
    header('Location: login.php');
    exit();
}

$id_client = (int) $_SESSION['id_client'];
$section = $_GET['section'] ?? 'info';
$msg_carte = "";
$msg_abo = "";

/**
 * Calcule automatiquement la date de fin (Y-m-d) à partir d'une date de début
 * selon le type d'abonnement : Hebdomadaire, Mensuel ou Annuel.
 */
function calculerDateFinAbonnement(string $type, string $dateDebut): string
{
    $dt = new DateTimeImmutable($dateDebut);
    switch (strtoupper(trim($type))) {
        case 'HEBDOMADAIRE':
            return $dt->modify('+7 days')->format('Y-m-d');
        case 'ANNUEL':
        case 'ANNUELLE':
            return $dt->modify('+1 year')->format('Y-m-d');
        case 'MENSUEL':
        default:
            return $dt->modify('+1 month')->format('Y-m-d');
    }
}

/**
 * Détermine en PHP si un abonnement est ACTIF ou INACTIF selon son statut et sa date_fin.
 */
function determinerStatutEffectifAbonnement(string $statutStocke, string $dateFin, string $dateDuJour): string
{
    $statutNorm = strtoupper(trim($statutStocke));
    if ($statutNorm !== 'ACTIF') {
        return 'INACTIF';
    }
    if ($dateFin < $dateDuJour) {
        return 'INACTIF';
    }
    return 'ACTIF';
}

// 1. Enregistrement d'une nouvelle carte RFID (onglet Inscription)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['enregistrer_carte'])) {
    $uid = strtoupper(trim($_POST['uid'] ?? ''));
    $statut = trim($_POST['statut'] ?? 'Actif');
    $date_attribution = date('Y-m-d');

    if (!empty($uid)) {
        try {
            $sql = "INSERT INTO carte_rfid (uid, statut, date_attribution, id_client) VALUES (?, ?, ?, ?)";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$uid, $statut, $date_attribution, $id_client]);
            $msg_carte = "Carte RFID ($uid) enregistrée avec succès !";
        } catch (PDOException $e) {
            $msg_carte = "Erreur : Cet UID de carte existe déjà.";
        }
    } else {
        $msg_carte = "Veuillez entrer l'UID de la carte.";
    }
}

// 2. Changement rapide de statut (Actif / Inactif) d'une carte RFID existante
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['changer_statut_carte'])) {
    $uid_cible = strtoupper(trim($_POST['uid_carte_statut'] ?? ''));
    $nouveau_statut_carte = trim($_POST['nouveau_statut_carte'] ?? 'Actif');

    if (!empty($uid_cible) && in_array($nouveau_statut_carte, ['Actif', 'Inactif'], true)) {
        $upd_carte = $pdo->prepare("UPDATE carte_rfid SET statut = ? WHERE uid = ? AND id_client = ?");
        $upd_carte->execute([$nouveau_statut_carte, $uid_cible, $id_client]);
        $msg_carte = "Statut de la carte $uid_cible mis à jour : $nouveau_statut_carte.";
    }
}

// 3. Création d'un abonnement avec calcul automatique de date_fin et statut déterminé par PHP
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['creer_abonnement'])) {
    $uid_carte = strtoupper(trim($_POST['uid_carte'] ?? ''));
    $type_saisi = strtoupper(trim($_POST['type'] ?? 'Mensuel'));
    $date_debut = date('Y-m-d');

    $types_autorises = [
        'HEBDOMADAIRE' => 'Hebdomadaire',
        'MENSUEL'      => 'Mensuel',
        'ANNUEL'       => 'Annuel',
    ];

    $type = $types_autorises[$type_saisi] ?? 'Mensuel';
    $date_fin = calculerDateFinAbonnement($type, $date_debut);

    // PHP décide du statut initial selon la validité de la période d'abonnement
    $statut_abo = determinerStatutEffectifAbonnement('ACTIF', $date_fin, $date_debut);

    // Vérifie que la carte appartient bien au client connecté
    $check = $pdo->prepare("SELECT uid FROM carte_rfid WHERE uid = ? AND id_client = ?");
    $check->execute([$uid_carte, $id_client]);

    if ($check->fetch()) {
        $ins = $pdo->prepare("
            INSERT INTO abonnement (type, date_debut, date_fin, statut_abonnement, uid_carte)
            VALUES (?, ?, ?, ?, ?)
        ");
        $ins->execute([$type, $date_debut, $date_fin, $statut_abo, $uid_carte]);
        $msg_abo = "Abonnement ($type) enregistré avec le statut $statut_abo. Date de fin calculée : $date_fin.";
    } else {
        $msg_abo = "Erreur : Carte introuvable pour ce compte.";
    }
}

// 4. Changement rapide de statut (ACTIF / INACTIF) d'un abonnement existant
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['changer_statut_abo'])) {
    $id_abo = (int) ($_POST['id_abonnement'] ?? 0);
    $nouveau_statut = strtoupper(trim($_POST['nouveau_statut'] ?? 'ACTIF'));
    $auj = date('Y-m-d');

    if (in_array($nouveau_statut, ['ACTIF', 'INACTIF'], true) && $id_abo > 0) {
        $stmt_check_abo = $pdo->prepare("
            SELECT ab.date_fin
            FROM abonnement ab
            INNER JOIN carte_rfid cr ON ab.uid_carte = cr.uid
            WHERE ab.id_abonnement = ? AND cr.id_client = ?
        ");
        $stmt_check_abo->execute([$id_abo, $id_client]);
        $ligne_abo = $stmt_check_abo->fetch(PDO::FETCH_ASSOC);

        if ($ligne_abo) {
            if ($nouveau_statut === 'ACTIF' && $ligne_abo['date_fin'] < $auj) {
                $statut_final = 'INACTIF';
                $msg_abo = "Cet abonnement est expiré (fin le {$ligne_abo['date_fin']}) : PHP le maintient INACTIF.";
            } else {
                $statut_final = $nouveau_statut;
                $msg_abo = "Statut de l'abonnement mis à jour par PHP : $statut_final.";
            }

            $upd = $pdo->prepare("UPDATE abonnement SET statut_abonnement = ? WHERE id_abonnement = ?");
            $upd->execute([$statut_final, $id_abo]);
        }
    }
}

$date_aujourd_hui = date('Y-m-d');
$date_fin_mensuel_initiale = calculerDateFinAbonnement('Mensuel', $date_aujourd_hui);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <title>Tableau de bord - SmartBus</title>
    <link rel="stylesheet" href="style.css">
    <style>
        .dash-card form input, .dash-card form select {
            width: 100%;
            padding: 10px;
            margin: 8px 0 14px 0;
            border: 1px solid #ced4da;
            border-radius: 6px;
            box-sizing: border-box;
        }
        .dash-card form button {
            padding: 10px 18px;
            background-color: #0056b3;
            color: white;
            border: none;
            border-radius: 6px;
            cursor: pointer;
            font-weight: 600;
        }
        .dash-card form button:hover { background-color: #004085; }
        .abo-item {
            border: 1px solid #dee2e6;
            border-radius: 6px;
            padding: 12px;
            margin-bottom: 12px;
            background: #f8f9fa;
        }
        .date-calculee-box {
            background: #eef5ff;
            border: 1px solid #b6d4fe;
            color: #084298;
            padding: 10px 12px;
            border-radius: 6px;
            margin: 6px 0 14px 0;
            font-weight: 600;
        }
        .inline-form {
            display: inline-block;
            margin-top: 8px;
        }
        .inline-form button {
            padding: 6px 12px !important;
            font-size: 13px;
        }
    </style>
</head>
<body>

    <header class="dash-header">
        <h1>Smart TICKET  - Espace Client</h1>
        <div>
            <span>Bonjour, <strong><?php echo htmlspecialchars(strtoupper($_SESSION['prenom'] . ' ' . $_SESSION['nom'])); ?></strong> !</span>
        </div>
    </header>

    <nav class="dash-nav">
        <a href="dashboard.php?section=info" class="<?php if ($section == 'info') echo 'active'; ?>">Information générale</a>
        <a href="dashboard.php?section=profil" class="<?php if ($section == 'profil') echo 'active'; ?>">Profil</a>
        <a href="dashboard.php?section=abonnement" class="<?php if ($section == 'abonnement') echo 'active'; ?>">Abonnement</a>
        <a href="dashboard.php?section=inscription" class="<?php if ($section == 'inscription') echo 'active'; ?>">Inscription</a>
        <a href="logout.php" style="color: #ff6b6b; margin-left: auto;">Déconnexion</a>
    </nav>

    <div class="dash-container">
        <div class="dash-card">
            <?php
            switch ($section) {
                case 'profil':
                    echo "<h2>Mon Profil</h2><br>";
                    echo "<p><strong>Nom :</strong> " . htmlspecialchars($_SESSION['nom']) . "</p><br>";
                    echo "<p><strong>Prénom :</strong> " . htmlspecialchars($_SESSION['prenom']) . "</p>";
                    break;

                case 'abonnement':
                    echo "<h2>Mes Abonnements</h2><br>";

                    if (!empty($msg_abo)) {
                        $couleur_abo = (strpos($msg_abo, 'Erreur') !== false || strpos($msg_abo, 'expiré') !== false) ? 'red' : 'green';
                        echo "<p style='color: $couleur_abo; margin-bottom: 15px;'>" . htmlspecialchars($msg_abo) . "</p>";
                    }

                    // Récupère les cartes RFID enregistrées pour ce client
                    $stmt_cartes = $pdo->prepare("SELECT uid, statut, date_attribution FROM carte_rfid WHERE id_client = ?");
                    $stmt_cartes->execute([$id_client]);
                    $cartes_client = $stmt_cartes->fetchAll(PDO::FETCH_ASSOC);

                    if (empty($cartes_client)) {
                        echo "<p>Aucun abonnement actif pour le moment. Votre carte RFID doit être enregistrée dans l'onglet Inscription pour souscrire.</p>";
                    } else {
                        // Liste des abonnements existants pour les cartes du client
                        $stmt_abos = $pdo->prepare("
                            SELECT ab.id_abonnement, ab.type, ab.date_debut, ab.date_fin, ab.statut_abonnement, ab.uid_carte
                            FROM abonnement ab
                            INNER JOIN carte_rfid cr ON ab.uid_carte = cr.uid
                            WHERE cr.id_client = ?
                            ORDER BY ab.id_abonnement DESC
                        ");
                        $stmt_abos->execute([$id_client]);
                        $abos_client = $stmt_abos->fetchAll(PDO::FETCH_ASSOC);

                        if (!empty($abos_client)) {
                            $stmt_sync_abo = $pdo->prepare("UPDATE abonnement SET statut_abonnement = ? WHERE id_abonnement = ?");

                            foreach ($abos_client as $abo) {
                                $statut_effectif = determinerStatutEffectifAbonnement(
                                    (string) $abo['statut_abonnement'],
                                    (string) $abo['date_fin'],
                                    $date_aujourd_hui
                                );

                                // Synchronise en base si PHP détecte un changement (ex. abonnement expiré)
                                if (strtoupper(trim((string) $abo['statut_abonnement'])) !== $statut_effectif) {
                                    $stmt_sync_abo->execute([$statut_effectif, (int) $abo['id_abonnement']]);
                                }

                                $nouveau = ($statut_effectif === 'ACTIF') ? 'INACTIF' : 'ACTIF';
                                echo "<div class='abo-item'>";
                                echo "<p><strong>Carte UID :</strong> " . htmlspecialchars($abo['uid_carte']) . "</p>";
                                echo "<p><strong>Type :</strong> " . htmlspecialchars($abo['type']) . " | <strong>Début :</strong> " . htmlspecialchars($abo['date_debut']) . " | <strong>Expire le :</strong> " . htmlspecialchars($abo['date_fin']) . "</p>";
                                echo "<p><strong>Statut abonnement :</strong> <strong>" . htmlspecialchars($statut_effectif) . "</strong></p>";
                                echo "<form method='POST' action='dashboard.php?section=abonnement' class='inline-form'>";
                                echo "<input type='hidden' name='id_abonnement' value='" . (int) $abo['id_abonnement'] . "'>";
                                echo "<input type='hidden' name='nouveau_statut' value='$nouveau'>";
                                echo "<button type='submit' name='changer_statut_abo'>Passer à $nouveau</button>";
                                echo "</form>";
                                echo "</div>";
                            }
                        } else {
                            echo "<p style='margin-bottom: 15px;'>Aucun abonnement enregistré pour le moment. Activez-en un ci-dessous :</p>";
                        }

                        // Formulaire d'ajout d'abonnement (date de fin et statut calculés par PHP)
                        echo "<h3>Activer / Créer un abonnement</h3>";
                        echo '<form action="dashboard.php?section=abonnement" method="POST">
                                <label>Carte RFID enregistrée :</label>
                                <select name="uid_carte" required>';
                        foreach ($cartes_client as $c) {
                            $uid_val = htmlspecialchars($c['uid']);
                            echo "<option value='$uid_val'>$uid_val (Carte : " . htmlspecialchars($c['statut']) . ")</option>";
                        }
                        echo '</select>

                                <label>Type d\'abonnement :</label>
                                <select name="type" id="type_abonnement" required>
                                    <option value="Hebdomadaire">Hebdomadaire (+7 jours)</option>
                                    <option value="Mensuel" selected>Mensuel (+1 mois)</option>
                                    <option value="Annuel">Annuel (+1 an)</option>
                                </select>

                                <label>Date de début :</label>
                                <div class="date-calculee-box" id="affichage_date_debut">' . htmlspecialchars($date_aujourd_hui) . '</div>

                                <label>Date de fin (calculée automatiquement) :</label>
                                <div class="date-calculee-box" id="affichage_date_fin">' . htmlspecialchars($date_fin_mensuel_initiale) . '</div>

                                <button type="submit" name="creer_abonnement">Enregistrer l\'Abonnement</button>
                              </form>';

                        echo '<script>
                            (function() {
                                const selectType = document.getElementById("type_abonnement");
                                const boxFin = document.getElementById("affichage_date_fin");
                                const dateDebutStr = "' . $date_aujourd_hui . '";

                                function formatISO(d) {
                                    const y = d.getFullYear();
                                    const m = String(d.getMonth() + 1).padStart(2, "0");
                                    const day = String(d.getDate()).padStart(2, "0");
                                    return `${y}-${m}-${day}`;
                                }

                                function mettreAJourDateFin() {
                                    const [y, m, day] = dateDebutStr.split("-").map(Number);
                                    const dt = new Date(y, m - 1, day);
                                    const typeVal = selectType.value;

                                    if (typeVal === "Hebdomadaire") {
                                        dt.setDate(dt.getDate() + 7);
                                    } else if (typeVal === "Annuel") {
                                        dt.setFullYear(dt.getFullYear() + 1);
                                    } else {
                                        dt.setMonth(dt.getMonth() + 1);
                                    }
                                    boxFin.textContent = formatISO(dt);
                                }

                                if (selectType && boxFin) {
                                    selectType.addEventListener("change", mettreAJourDateFin);
                                    mettreAJourDateFin();
                                }
                            })();
                        </script>';
                    }
                    break;

                case 'inscription':
                    echo "<h2>Enregistrement de votre Carte RFID</h2><br>";
                    if (!empty($msg_carte)) {
                        $couleur = strpos($msg_carte, 'Erreur') !== false ? 'red' : 'green';
                        echo "<p style='color: $couleur; margin-bottom: 15px;'>" . htmlspecialchars($msg_carte) . "</p>";
                    }
                    echo '<form action="dashboard.php?section=inscription" method="POST">
                            <label>UID de la Carte RFID :</label>
                            <input type="text" name="uid" placeholder="Ex: 97950749" required>
                            
                            <label>Statut de la carte :</label>
                            <select name="statut">
                                <option value="Actif">Actif</option>
                                <option value="Inactif">Inactif</option>
                            </select>
                            
                            <button type="submit" name="enregistrer_carte">Associer la Carte</button>
                          </form>';

                    // Liste des cartes RFID enregistrées avec bouton de bascule Actif / Inactif
                    $stmt_liste = $pdo->prepare("SELECT uid, statut, date_attribution FROM carte_rfid WHERE id_client = ? ORDER BY date_attribution DESC");
                    $stmt_liste->execute([$id_client]);
                    $mes_cartes = $stmt_liste->fetchAll(PDO::FETCH_ASSOC);

                    if (!empty($mes_cartes)) {
                        echo "<hr style='margin: 20px 0;'><h3>Mes Cartes RFID</h3><br>";
                        foreach ($mes_cartes as $carte) {
                            $uid_aff = htmlspecialchars($carte['uid']);
                            $statut_aff = htmlspecialchars($carte['statut']);
                            $date_aff = htmlspecialchars($carte['date_attribution']);
                            $prochain_statut = (strtoupper(trim($carte['statut'])) === 'ACTIF') ? 'Inactif' : 'Actif';

                            echo "<div class='abo-item'>";
                            echo "<p><strong>UID :</strong> $uid_aff | <strong>Attribuée le :</strong> $date_aff</p>";
                            echo "<p><strong>Statut carte :</strong> <strong>$statut_aff</strong></p>";
                            echo "<form method='POST' action='dashboard.php?section=inscription' class='inline-form'>";
                            echo "<input type='hidden' name='uid_carte_statut' value='$uid_aff'>";
                            echo "<input type='hidden' name='nouveau_statut_carte' value='$prochain_statut'>";
                            echo "<button type='submit' name='changer_statut_carte'>Passer la carte en $prochain_statut</button>";
                            echo "</form>";
                            echo "</div>";
                        }
                    }
                    break;

                case 'info':
                default:
                    echo "<h2>Informations Générales</h2><br>";
                    echo "<p>Bienvenue sur votre plateforme SmartBus. Utilisez le menu ci-dessus pour naviguer entre vos abonnements, votre profil et l'enregistrement de votre carte RFID de transport.</p>";
                    break;
            }
            ?>
        </div>
    </div>

</body>
</html>
