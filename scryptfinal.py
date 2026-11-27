from datetime import date
import time
import mysql.connector
import serial

# --- CONFIGURATION BASE DE DONNEES (XAMPP sur le PC) ---
DB_CONFIG = {
    "host": "10.153.220.56",  
    "port": 3307,
    "user": "Aida",
    "password": "TDSIa2026",
    "database": "mon_site_db",
}

# --- CONFIGURATION PORT SERIE USB ---
SERIAL_PORT = "/dev/ttyUSB0"  
BAUD_RATE = 9600


def initialiser_systeme():
    """Initialise les connexions MariaDB/MySQL et port serie."""
    try:
        db = mysql.connector.connect(**DB_CONFIG)
        print("[DATABASE] Connexion reussie a mon_site_db.")
    except mysql.connector.Error as err:
        print(f"[ERREUR DB] Impossible de se connecter a la base : {err}")
        exit(1)

    try:
        ser = serial.Serial(SERIAL_PORT, BAUD_RATE, timeout=1)
        time.sleep(2)
        print(f"[SERIAL] Communication ouverte sur {SERIAL_PORT}.")
    except Exception as e:
        print(f"[ERREUR SERIE] Impossible d'ouvrir le port {SERIAL_PORT} : {e}")
        exit(1)

    return db, ser


def traiter_carte(uid_scanne, db, ser):
    """Verifie l'UID et le statut ACTIF/INACTIF de l'abonnement dans mon_site-db."""
    if not db.is_connected():
        db.ping(reconnect=True, attempts=3, delay=1)

    cursor = db.cursor()
    uid_propre = uid_scanne.strip().upper()
    print(f"\n[SCAN] UID recu : {uid_propre}")

    query = """
        SELECT
            c.prenom,
            c.nom,
            cr.statut AS statut_carte,
            ab.statut_abonnement,
            ab.date_fin
        FROM carte_rfid cr
        LEFT JOIN client c ON cr.id_client = c.id_client
        LEFT JOIN abonnement ab ON ab.uid_carte = cr.uid
        WHERE UPPER(TRIM(cr.uid)) = %s
        ORDER BY ab.id_abonnement DESC
        LIMIT 1
    """
    cursor.execute(query, (uid_propre,))
    resultat = cursor.fetchone()
    cursor.close()

    if not resultat:
        print(" -> RESULTAT : REFUSE (Carte non enregistree)")
        reponse = "NOK:Inconnu\n"
    else:
        prenom, nom, statut_carte, statut_abo, date_fin = resultat
        nom_complet = f"{prenom or ''} {nom or ''}".strip() or "Passager"

        carte_statut = (statut_carte or "").strip().upper()
        abo_statut = (statut_abo or "").strip().upper()

        # Vérification de la date de fin si elle est renseignée
        date_valide = True
        if date_fin is not None:
            if isinstance(date_fin, str):
                date_fin_obj = date.fromisoformat(date_fin[:10])
            else:
                date_fin_obj = date_fin
            date_valide = date_fin_obj >= date.today()

        # Priorité au statut d'abonnement ACTIF / INACTIF saisi sur le site
        if abo_statut == "ACTIF" and carte_statut != "INACTIF" and date_valide:
            print(f" -> RESULTAT : ACCES ACCORDE a {nom_complet}")
            reponse = f"OK:{nom_complet}\n"
        elif abo_statut == "INACTIF" or not date_valide:
            print(f" -> RESULTAT : REFUSE (Abonnement INACTIF ou expire pour {nom_complet})")
            reponse = "NOK:Abonn. Inactif\n"
        else:
            print(f" -> RESULTAT : REFUSE (Carte inactive pour {nom_complet})")
            reponse = "NOK:Carte Inactive\n"

    ser.write(reponse.encode("utf-8"))
    print(f"[LIAISON SERIE] Reponse transmise : {reponse.strip()}")


def main():
    db, ser = initialiser_systeme()
    print("\n==========================================")
    print("      SYSTEME SMARTBUS PRET (ACTIF/INACTIF) ")
    print("==========================================")

    try:
        while True:
            if ser.in_waiting > 0:
                ligne = ser.readline().decode("utf-8", errors="ignore").strip()
                if ligne:
                    traiter_carte(ligne, db, ser)
            time.sleep(0.05)
    except KeyboardInterrupt:
        print("\n[FIN] Arret du serveur SmartBus.")
    finally:
        ser.close()
        db.close()


if __name__ == "__main__":
    main()