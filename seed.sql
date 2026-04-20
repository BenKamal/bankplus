-- ================================================================
--  BANKPLUS — DONNÉES DE TEST CORRIGÉES v3.0
--  Compatible avec bankplus_base.sql
--
--  ┌──────────────────────────────┬───────────────┬──────────────┐
--  │ Email                        │ Mot de passe  │ Rôle         │
--  ├──────────────────────────────┼───────────────┼──────────────┤
--  │ superadmin@bankplus.com      │ password      │ super_admin  │
--  │ admin@bankplus.com           │ password      │ admin        │
--  │ agent@bankplus.com           │ password      │ agent        │
--  │ kofi.mensah@email.com        │ password      │ utilisateur  │
--  │ amina.diallo@email.com       │ password      │ utilisateur  │
--  │ pierre.dupont@email.com      │ password      │ utilisateur  │
--  │ fatou.sow@email.com          │ password      │ utilisateur  │
--  │ david.martin@email.com       │ password      │ utilisateur  │
--  │ koffi.agbodo@email.com       │ password      │ (en attente) │
--  └──────────────────────────────┴───────────────┴──────────────┘
--
--  IMPORTANT — Mots de passe :
--    Tous les comptes de test utilisent le mot de passe "password".
--    Hash bcrypt cost 10 :
--      $2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.
--
--    Pour la production, régénérer avec :
--      password_hash('VotreMotDePasse', PASSWORD_BCRYPT, ['cost' => 12])
--
--  SOLDES DES WALLETS (après toutes les transactions) :
--    Kofi   (wallet 1) :  1 200 000 XOF  (solde disponible)
--    Amina  (wallet 2) :    875 500 XOF
--    Pierre (wallet 3) :  3 325,50 EUR    (inclut palier 1 reçu de David)
--    Fatou  (wallet 4) :    320 000 XOF
--    David  (wallet 5) :      7 750 EUR   (solde_bloque = 375 EUR, palier 2/4 en cours)
--    Koffi  (wallet 6) :          0 XOF   (compte en attente de validation)
--
--  TRANSFERT EN COURS :
--    David → Pierre  : 500 EUR  ·  palier 2/4  ·  statut en_attente_code
-- ================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ================================================================
--  NETTOYAGE (ordre respectant les FK)
-- ================================================================
TRUNCATE TABLE logs_validation;
TRUNCATE TABLE codes_validation;
TRUNCATE TABLE transferts_en_cours;
TRUNCATE TABLE notifications;
TRUNCATE TABLE historique_solde;
TRUNCATE TABLE transactions;
TRUNCATE TABLE wallets;
TRUNCATE TABLE role_permissions;
TRUNCATE TABLE permissions;
TRUNCATE TABLE utilisateurs;
TRUNCATE TABLE administrateurs;
TRUNCATE TABLE roles;
TRUNCATE TABLE devises;
TRUNCATE TABLE limites_transaction;

-- Remise à zéro des auto-incréments
ALTER TABLE roles                 AUTO_INCREMENT = 1;
ALTER TABLE administrateurs       AUTO_INCREMENT = 1;
ALTER TABLE utilisateurs          AUTO_INCREMENT = 1;
ALTER TABLE wallets               AUTO_INCREMENT = 1;
ALTER TABLE transactions          AUTO_INCREMENT = 1;
ALTER TABLE historique_solde      AUTO_INCREMENT = 1;
ALTER TABLE notifications         AUTO_INCREMENT = 1;
ALTER TABLE transferts_en_cours   AUTO_INCREMENT = 1;
ALTER TABLE codes_validation      AUTO_INCREMENT = 1;
ALTER TABLE logs_validation       AUTO_INCREMENT = 1;

-- ================================================================
--  DEVISES
-- ================================================================
INSERT INTO devises (code, nom, symbole, taux_base, pays_code, actif, est_defaut) VALUES
('XOF', 'Franc CFA Ouest-Africain',    'FCFA',   1.00000000, 'BJ', 1, 1),
('EUR', 'Euro',                         '€',    655.95700000, 'FR', 1, 0),
('USD', 'Dollar américain',             '$',    610.35000000, 'US', 1, 0),
('GBP', 'Livre sterling',               '£',    780.12000000, 'GB', 1, 0),
('XAF', 'Franc CFA Afrique Centrale',   'FCFA',   1.00000000, 'CM', 1, 0),
('GHS', 'Cedi ghanéen',                 'GH₵',   39.80000000, 'GH', 1, 0),
('NGN', 'Naira nigérian',               '₦',      0.42000000, 'NG', 1, 0),
('MAD', 'Dirham marocain',              'DH',    62.50000000, 'MA', 1, 0),
('CAD', 'Dollar canadien',              'C$',   451.20000000, 'CA', 1, 0),
('CNY', 'Yuan chinois',                 '¥',     84.10000000, 'CN', 1, 0);

-- ================================================================
--  LIMITES DE TRANSACTION
-- ================================================================
INSERT INTO limites_transaction
    (type_compte, operation, montant_min, montant_max_journee, montant_max_mensuel, nb_max_journee)
VALUES
('standard',   'virement',   500,    500000,   2000000,  10),
('standard',   'retrait',   1000,    200000,   1000000,   5),
('standard',   'depot',      500,   1000000,   5000000, NULL),
('premium',    'virement',   500,   2000000,  10000000,  30),
('premium',    'retrait',   1000,   1000000,   5000000,  15),
('premium',    'depot',      500,   5000000,  20000000, NULL),
('entreprise', 'virement',   500,  10000000,  50000000, NULL),
('entreprise', 'retrait',   1000,   5000000,  20000000, NULL),
('entreprise', 'depot',      500,  20000000, 100000000, NULL);

-- ================================================================
--  RÔLES
-- ================================================================
INSERT INTO roles (id, code, nom, description, couleur, icone) VALUES
(1, 'super_admin', 'Super Administrateur',
   'Accès total. Seul habilité à gérer équipe, rôles et configuration.',
   '#F97316', 'fa-crown'),
(2, 'admin', 'Administrateur',
   'Gestion complète utilisateurs, transactions, transferts et crédits.',
   '#0EA5E9', 'fa-user-shield'),
(3, 'agent', 'Agent',
   'Traitement des demandes et génération de codes.',
   '#14B8A6', 'fa-user-tie'),
(4, 'auditeur', 'Auditeur',
   'Lecture seule sur rapports et historiques.',
   '#A855F7', 'fa-glasses');

-- ================================================================
--  PERMISSIONS  (24 entrées)
-- ================================================================
INSERT INTO permissions (id, code, module, action, description) VALUES
( 1, 'utilisateurs.voir',      'utilisateurs', 'voir',      'Consulter la liste'),
( 2, 'utilisateurs.detail',    'utilisateurs', 'detail',    'Voir la fiche détaillée'),
( 3, 'utilisateurs.creer',     'utilisateurs', 'creer',     'Créer un compte'),
( 4, 'utilisateurs.modifier',  'utilisateurs', 'modifier',  'Modifier les informations'),
( 5, 'utilisateurs.suspendre', 'utilisateurs', 'suspendre', 'Activer ou suspendre'),
( 6, 'utilisateurs.supprimer', 'utilisateurs', 'supprimer', 'Supprimer (soft delete)'),
( 7, 'utilisateurs.kyc',       'utilisateurs', 'kyc',       'Valider le KYC'),
( 8, 'transactions.voir',      'transactions', 'voir',      'Consulter l historique'),
( 9, 'transactions.detail',    'transactions', 'detail',    'Voir le détail'),
(10, 'credits.creer',          'credits',      'creer',     'Créditer un wallet'),
(11, 'credits.debiter',        'credits',      'debiter',   'Débiter un wallet'),
(12, 'transferts.voir',        'transferts',   'voir',      'Consulter les transferts'),
(13, 'transferts.code',        'transferts',   'code',      'Générer les codes'),
(14, 'transferts.annuler',     'transferts',   'annuler',   'Annuler un transfert'),
(15, 'devises.voir',           'devises',      'voir',      'Consulter les devises'),
(16, 'devises.gerer',          'devises',      'gerer',     'Gérer les devises'),
(17, 'codes.voir',             'codes',        'voir',      'Consulter les codes'),
(18, 'codes.generer',          'codes',        'generer',   'Générer un code'),
(19, 'rapports.voir',          'rapports',     'voir',      'Accéder aux rapports'),
(20, 'rapports.exporter',      'rapports',     'exporter',  'Exporter les données'),
(21, 'equipe.voir',            'equipe',       'voir',      'Voir l équipe'),
(22, 'equipe.gerer',           'equipe',       'gerer',     'Gérer le personnel'),
(23, 'parametres.voir',        'parametres',   'voir',      'Consulter les paramètres'),
(24, 'parametres.modifier',    'parametres',   'modifier',  'Modifier la configuration');

-- ================================================================
--  ASSOCIATIONS RÔLES ↔ PERMISSIONS
-- ================================================================
-- super_admin : toutes (1-24)
INSERT INTO role_permissions (role_id, permission_id)
SELECT 1, id FROM permissions;

-- admin : tout sauf supprimer(6), gerer équipe(22), modifier paramètres(24)
INSERT INTO role_permissions (role_id, permission_id)
VALUES (2,1),(2,2),(2,3),(2,4),(2,5),(2,7),
       (2,8),(2,9),(2,10),(2,11),(2,12),(2,13),(2,14),
       (2,15),(2,16),(2,17),(2,18),(2,19),(2,20),(2,21),(2,23);

-- agent : opérationnel de base
INSERT INTO role_permissions (role_id, permission_id)
VALUES (3,1),(3,2),(3,7),(3,8),(3,9),(3,10),(3,12),(3,13),(3,15),(3,17),(3,18);

-- auditeur : lecture seule
INSERT INTO role_permissions (role_id, permission_id)
VALUES (4,1),(4,2),(4,8),(4,9),(4,12),(4,15),(4,17),(4,19),(4,20),(4,21);

-- ================================================================
--  ADMINISTRATEURS
--  Hash unique : $2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.
--  Correspond au mot de passe : "password"
-- ================================================================
INSERT INTO administrateurs
    (id, nom, prenom, email, telephone, mot_de_passe,
     role, role_id, statut, derniere_connexion, created_at)
VALUES
(1,
 'BANKPLUS',  'Super Admin',
 'superadmin@bankplus.com', '+22961000001',
 '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.',
 'super_admin', 1, 'actif',
 '2025-04-18 08:00:00', '2024-01-01 00:00:00'),

(2,
 'KONAN',     'Ama',
 'admin@bankplus.com',      '+22961000002',
 '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.',
 'admin', 2, 'actif',
 '2025-04-17 14:30:00', '2024-01-05 09:00:00'),

(3,
 'TRAORÉ',    'Issouf',
 'agent@bankplus.com',      '+22961000003',
 '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.',
 'agent', 3, 'actif',
 '2025-04-16 10:15:00', '2024-01-10 09:00:00');

-- ================================================================
--  UTILISATEURS
-- ================================================================
INSERT INTO utilisateurs
    (id, nom, prenom, email, telephone, sexe, date_naissance,
     pays, ville, adresse, type_piece, numero_piece,
     type_compte, devise, mot_de_passe, statut,
     kyc_verifie, kyc_verifie_le, kyc_admin_id,
     email_verifie, derniere_connexion, created_at)
VALUES
-- 1. Kofi MENSAH — standard, Bénin, 1 200 000 XOF
(1,'MENSAH','Kofi','kofi.mensah@email.com','+22961234567',
 'M','1990-03-15','Bénin','Cotonou',
 '123 Rue des Cocotiers, Cadjèhoun',
 'carte_nationale','BJ-CN-2019-001234',
 'standard','XOF',
 '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.',
 'actif', 1,'2024-01-11 09:00:00', 2,
 1,'2025-04-10 14:23:00','2024-01-10 08:30:00'),

-- 2. Amina DIALLO — standard, Sénégal, 875 500 XOF
(2,'DIALLO','Amina','amina.diallo@email.com','+22177654321',
 'F','1995-07-22','Sénégal','Dakar',
 '45 Avenue Cheikh Anta Diop, Plateau',
 'passeport','SN-P-2022-987654',
 'standard','XOF',
 '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.',
 'actif', 1,'2024-01-13 11:00:00', 2,
 1,'2025-04-09 08:45:00','2024-01-12 10:00:00'),

-- 3. Pierre DUPONT — standard, France, 3 325,50 EUR
(3,'DUPONT','Pierre','pierre.dupont@email.com','+33612345678',
 'M','1985-11-30','France','Paris',
 '12 Rue de la Paix, 75002',
 'carte_nationale','FR-CI-111222333',
 'standard','EUR',
 '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.',
 'actif', 0, NULL, NULL,
 1, NULL,'2024-01-14 09:00:00'),

-- 4. Fatou SOW — standard, Mali, 320 000 XOF
(4,'SOW','Fatou','fatou.sow@email.com','+22366778899',
 'F','1998-04-05','Mali','Bamako',
 '78 Rue Soundiata Keïta, Hippodrome',
 'passeport','ML-P-2021-445566',
 'standard','XOF',
 '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.',
 'actif', 1,'2024-02-02 08:30:00', 2,
 1,'2025-04-08 17:10:00','2024-02-01 08:00:00'),

-- 5. David MARTIN — premium, France, 7 750 EUR (375 EUR bloqués)
(5,'MARTIN','David','david.martin@email.com','+33698765432',
 'M','1980-09-14','France','Lyon',
 '8 Place Bellecour, 69002',
 'passeport','FR-P-987654321',
 'premium','EUR',
 '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.',
 'actif', 1,'2024-01-21 14:00:00', 1,
 1,'2025-04-15 11:30:00','2024-01-20 13:00:00'),

-- 6. Koffi AGBODO — en attente, non validé, 0 XOF
(6,'AGBODO','Koffi','koffi.agbodo@email.com','+22990112233',
 'M','2000-01-15','Bénin','Porto-Novo',
 '5 Rue de l Indépendance, Centre-ville',
 'carte_nationale','BJ-CN-2023-009988',
 'standard','XOF',
 '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.',
 'en_attente', 0, NULL, NULL,
 0, NULL,'2025-04-01 10:00:00');

-- ================================================================
--  WALLETS
--  Soldes calculés à partir de l'ensemble des transactions ci-dessous
-- ================================================================
INSERT INTO wallets (id, user_id, devise, solde, solde_bloque, statut, numero_compte, created_at) VALUES
-- Kofi : +500 000 - 75 000 + 50 000 + 750 000 - 25 000 = 1 200 000 XOF
(1, 1, 'XOF', 1200000.0000,  0.0000, 'actif', 'BJ412345678901', '2024-01-10 09:00:00'),

-- Amina : +300 000 + 75 000 - 50 000 + 300 000 + 250 500 = 875 500 XOF
(2, 2, 'XOF',  875500.0000,  0.0000, 'actif', 'SN498765432100', '2024-01-12 10:00:00'),

-- Pierre : +3 200,50 (crédit) + 125 (palier 1 de David) = 3 325,50 EUR
(3, 3, 'EUR',   3325.5000,   0.0000, 'actif', 'FR311223344551', '2024-01-14 09:00:00'),

-- Fatou  : +200 000 + 95 000 + 25 000 = 320 000 XOF
(4, 4, 'XOF',  320000.0000,  0.0000, 'actif', 'ML455667788990', '2024-02-01 08:00:00'),

-- David  : +8 000 EUR → init transfert 500 EUR :
--   solde     = 8 000 - 125 (pré-déduction palier 1) - 125 (pré-déduction palier 2) = 7 750 EUR
--   bloqué    = 500 (total bloqué) - 125 (palier 1 déblocage) = 375 EUR
(5, 5, 'EUR',   7750.0000,  375.0000, 'actif', 'FR598877665542', '2024-01-20 13:00:00'),

-- Koffi  : compte en attente, solde nul
(6, 6, 'XOF',      0.0000,   0.0000, 'actif', 'BJ600998877663', '2025-04-01 10:00:00');

-- ================================================================
--  TRANSACTIONS (14 entrées, ordre chronologique)
-- ================================================================
INSERT INTO transactions
    (id, reference,
     wallet_source_id, wallet_destination_id, admin_id,
     type, montant, devise_source, devise_destination,
     taux_conversion, montant_converti, frais,
     statut, description, ip_source, validee_le, created_at)
VALUES

-- 1 — Crédit ouverture compte Kofi (500 000 XOF)
(1, 'ADM-20240110-KF000001',
 NULL, 1, 1,
 'credit_admin', 500000.0000, 'XOF','XOF', 1.0, 500000.0000, 0,
 'validee', 'Crédit d ouverture de compte — Kofi MENSAH',
 '127.0.0.1', '2024-01-10 09:30:00', '2024-01-10 09:30:00'),

-- 2 — Crédit ouverture compte Amina (300 000 XOF)
(2, 'ADM-20240112-AM000001',
 NULL, 2, 1,
 'credit_admin', 300000.0000, 'XOF','XOF', 1.0, 300000.0000, 0,
 'validee', 'Crédit d ouverture de compte — Amina DIALLO',
 '127.0.0.1', '2024-01-12 11:15:00', '2024-01-12 11:15:00'),

-- 3 — Crédit ouverture compte Pierre (3 200,50 EUR)
(3, 'ADM-20240115-PI000001',
 NULL, 3, 1,
 'credit_admin', 3200.5000, 'EUR','EUR', 1.0, 3200.5000, 0,
 'validee', 'Crédit d ouverture de compte — Pierre DUPONT',
 '127.0.0.1', '2024-01-15 10:00:00', '2024-01-15 10:00:00'),

-- 4 — Crédit ouverture compte David (8 000 EUR)
(4, 'ADM-20240120-DV000001',
 NULL, 5, 1,
 'credit_admin', 8000.0000, 'EUR','EUR', 1.0, 8000.0000, 0,
 'validee', 'Dépôt initial compte premium — David MARTIN',
 '127.0.0.1', '2024-01-20 15:00:00', '2024-01-20 15:00:00'),

-- 5 — Crédit ouverture compte Fatou (200 000 XOF)
(5, 'ADM-20240201-FT000001',
 NULL, 4, 2,
 'credit_admin', 200000.0000, 'XOF','XOF', 1.0, 200000.0000, 0,
 'validee', 'Crédit d ouverture de compte — Fatou SOW',
 '127.0.0.1', '2024-02-01 09:00:00', '2024-02-01 09:00:00'),

-- 6 — Virement Kofi → Amina (75 000 XOF)
(6, 'TXN-20240215-KF2AM001',
 1, 2, NULL,
 'virement', 75000.0000, 'XOF','XOF', 1.0, 75000.0000, 0,
 'validee', 'Remboursement prêt',
 '192.168.1.10', '2024-02-15 14:00:00', '2024-02-15 14:00:00'),

-- 7 — Virement Amina → Kofi (50 000 XOF)
(7, 'TXN-20240301-AM2KF001',
 2, 1, NULL,
 'virement', 50000.0000, 'XOF','XOF', 1.0, 50000.0000, 0,
 'validee', 'Partage frais voyage',
 '192.168.1.11', '2024-03-01 10:00:00', '2024-03-01 10:00:00'),

-- 8 — Virement ÉCHOUÉ Fatou → Kofi (solde insuffisant)
(8, 'TXN-20240310-FAIL0001',
 4, 1, NULL,
 'virement', 500000.0000, 'XOF','XOF', 1.0, 0.0000, 0,
 'echouee', 'Tentative virement — solde insuffisant',
 '192.168.1.12', NULL, '2024-03-10 16:00:00'),

-- 9 — Crédit supplémentaire Amina (300 000 XOF)
(9, 'ADM-20240320-AM000002',
 NULL, 2, 2,
 'credit_admin', 300000.0000, 'XOF','XOF', 1.0, 300000.0000, 0,
 'validee', 'Bonus de bienvenue — Amina DIALLO',
 '127.0.0.1', '2024-03-20 10:00:00', '2024-03-20 10:00:00'),

-- 10 — Crédit mensuel Kofi (750 000 XOF)
(10, 'ADM-20240401-KF000002',
 NULL, 1, 2,
 'credit_admin', 750000.0000, 'XOF','XOF', 1.0, 750000.0000, 0,
 'validee', 'Crédit mensuel — Kofi MENSAH',
 '127.0.0.1', '2024-04-01 08:00:00', '2024-04-01 08:00:00'),

-- 11 — Crédit complémentaire Amina (250 500 XOF)
(11, 'ADM-20240405-AM000003',
 NULL, 2, 2,
 'credit_admin', 250500.0000, 'XOF','XOF', 1.0, 250500.0000, 0,
 'validee', 'Crédit complémentaire — Amina DIALLO',
 '127.0.0.1', '2024-04-05 09:30:00', '2024-04-05 09:30:00'),

-- 12 — Crédit complémentaire Fatou (95 000 XOF)
(12, 'ADM-20240501-FT000002',
 NULL, 4, 2,
 'credit_admin', 95000.0000, 'XOF','XOF', 1.0, 95000.0000, 0,
 'validee', 'Crédit complémentaire — Fatou SOW',
 '127.0.0.1', '2024-05-01 08:00:00', '2024-05-01 08:00:00'),

-- 13 — Virement Kofi → Fatou (25 000 XOF)
(13, 'TXN-20250410-KF2FT001',
 1, 4, NULL,
 'virement', 25000.0000, 'XOF','XOF', 1.0, 25000.0000, 0,
 'validee', 'Aide alimentaire',
 '192.168.1.10', '2025-04-10 15:00:00', '2025-04-10 15:00:00'),

-- 14 — Palier 1/4 David → Pierre (125 EUR) — validé lors du palier 1
(14, 'TXN-20250414-DV2PI-P1',
 5, 3, NULL,
 'virement', 125.0000, 'EUR','EUR', 1.0, 125.0000, 0,
 'validee', 'Palier 1/4 — réf: TEC-20250414-DV2PI01',
 '192.168.1.20', '2025-04-14 10:00:00', '2025-04-14 10:00:00');

-- ================================================================
--  HISTORIQUE DES SOLDES
--  (entrées pour les transactions non-palier + tx14 du palier)
-- ================================================================
INSERT INTO historique_solde
    (id, wallet_id, transaction_id, solde_avant, variation, solde_apres, created_at)
VALUES
-- tx1 : crédit Kofi
( 1,  1,  1,       0.0000,  500000.0000,  500000.0000, '2024-01-10 09:30:00'),
-- tx2 : crédit Amina
( 2,  2,  2,       0.0000,  300000.0000,  300000.0000, '2024-01-12 11:15:00'),
-- tx3 : crédit Pierre
( 3,  3,  3,       0.0000,    3200.5000,    3200.5000, '2024-01-15 10:00:00'),
-- tx4 : crédit David
( 4,  5,  4,       0.0000,    8000.0000,    8000.0000, '2024-01-20 15:00:00'),
-- tx5 : crédit Fatou
( 5,  4,  5,       0.0000,  200000.0000,  200000.0000, '2024-02-01 09:00:00'),
-- tx6 : virement Kofi → Amina (expéditeur)
( 6,  1,  6,  500000.0000,  -75000.0000,  425000.0000, '2024-02-15 14:00:00'),
-- tx6 : virement Kofi → Amina (destinataire)
( 7,  2,  6,  300000.0000,   75000.0000,  375000.0000, '2024-02-15 14:00:00'),
-- tx7 : virement Amina → Kofi (expéditeur)
( 8,  2,  7,  375000.0000,  -50000.0000,  325000.0000, '2024-03-01 10:00:00'),
-- tx7 : virement Amina → Kofi (destinataire)
( 9,  1,  7,  425000.0000,   50000.0000,  475000.0000, '2024-03-01 10:00:00'),
-- tx9 : crédit Amina (bonus)
(10,  2,  9,  325000.0000,  300000.0000,  625000.0000, '2024-03-20 10:00:00'),
-- tx10 : crédit Kofi (mensuel)
(11,  1, 10,  475000.0000,  750000.0000, 1225000.0000, '2024-04-01 08:00:00'),
-- tx11 : crédit Amina (complémentaire)
(12,  2, 11,  625000.0000,  250500.0000,  875500.0000, '2024-04-05 09:30:00'),
-- tx12 : crédit Fatou (complémentaire)
(13,  4, 12,  200000.0000,   95000.0000,  295000.0000, '2024-05-01 08:00:00'),
-- tx13 : virement Kofi → Fatou (expéditeur)
(14,  1, 13, 1225000.0000,  -25000.0000, 1200000.0000, '2025-04-10 15:00:00'),
-- tx13 : virement Kofi → Fatou (destinataire)
(15,  4, 13,  295000.0000,   25000.0000,  320000.0000, '2025-04-10 15:00:00'),
-- tx14 : palier 1 David → Pierre
--   David : solde avant = 7875 (après init déduction palier1), variation = -125 (pré-déduction palier2)
(16,  5, 14,   7875.0000,    -125.0000,   7750.0000, '2025-04-14 10:00:00'),
--   Pierre : solde avant = 3200,50 (avant réception palier1)
(17,  3, 14,   3200.5000,     125.0000,   3325.5000, '2025-04-14 10:00:00');

-- ================================================================
--  TRANSFERT EN COURS (1 entrée — palier 2/4 en attente)
--
--  Flux David → Pierre  (500 EUR total, 4 paliers × 125 EUR)
--  État initial lors de sp_initier_transfert :
--    · David solde_bloque +=  500  →  500 bloqués
--    · David solde        -=  125  →  pré-déduction palier 1
--  Après validation palier 1 (tx14) :
--    · Pierre reçoit      +  125
--    · David bloqué       -=  125  →  375 bloqués restants
--    · David solde        -=  125  →  pré-déduction palier 2
--  Résultat courant : David  solde=7750, bloqué=375
-- ================================================================
INSERT INTO transferts_en_cours
    (id, reference,
     wallet_source_id, wallet_destination_id,
     montant_total, montant_par_palier, montant_transfere,
     palier_actuel, palier_total, statut,
     devise_source, devise_destination, description, ip_source,
     code_expire_le, created_at)
VALUES
(1, 'TEC-20250414-DV2PI01',
 5, 3,
 500.0000, 125.0000, 125.0000,
 2, 4, 'en_attente_code',
 'EUR', 'EUR', 'Virement test multi-paliers David → Pierre',
 '192.168.1.20',
 DATE_ADD(NOW(), INTERVAL 30 MINUTE),
 '2025-04-14 09:55:00');

-- ================================================================
--  NOTIFICATIONS
-- ================================================================
INSERT INTO notifications (id, user_id, transaction_id, titre, message, type, lu, lu_le, created_at)
VALUES
-- tx1 : crédit Kofi
(1, 1, 1,
 'Crédit reçu — ADM-20240110-KF000001',
 'Un crédit de 500 000 XOF a été ajouté à votre wallet.',
 'credit_admin', 1, '2024-01-10 10:00:00', '2024-01-10 09:30:00'),

-- tx2 : crédit Amina
(2, 2, 2,
 'Crédit reçu — ADM-20240112-AM000001',
 'Un crédit de 300 000 XOF a été ajouté à votre wallet.',
 'credit_admin', 1, '2024-01-12 12:00:00', '2024-01-12 11:15:00'),

-- tx3 : crédit Pierre
(3, 3, 3,
 'Crédit reçu — ADM-20240115-PI000001',
 'Un crédit de 3 200,50 EUR a été ajouté à votre wallet.',
 'credit_admin', 1, '2024-01-15 11:00:00', '2024-01-15 10:00:00'),

-- tx4 : crédit David
(4, 5, 4,
 'Crédit reçu — ADM-20240120-DV000001',
 'Dépôt initial de 8 000 EUR sur votre compte premium.',
 'credit_admin', 1, '2024-01-20 16:00:00', '2024-01-20 15:00:00'),

-- tx5 : crédit Fatou
(5, 4, 5,
 'Crédit reçu — ADM-20240201-FT000001',
 'Un crédit de 200 000 XOF a été ajouté à votre wallet.',
 'credit_admin', 1, '2024-02-01 10:00:00', '2024-02-01 09:00:00'),

-- tx6 : virement Kofi envoyé
(6, 1, 6,
 'Virement envoyé — TXN-20240215-KF2AM001',
 'Vous avez envoyé 75 000 XOF à Amina DIALLO.',
 'transaction_envoyee', 1, '2024-02-15 15:00:00', '2024-02-15 14:00:00'),

-- tx6 : virement Amina reçu
(7, 2, 6,
 'Virement reçu — TXN-20240215-KF2AM001',
 'Vous avez reçu 75 000 XOF de Kofi MENSAH.',
 'transaction_recue', 1, '2024-02-15 15:00:00', '2024-02-15 14:00:00'),

-- tx7 : virement Amina envoyé
(8, 2, 7,
 'Virement envoyé — TXN-20240301-AM2KF001',
 'Vous avez envoyé 50 000 XOF à Kofi MENSAH.',
 'transaction_envoyee', 1, '2024-03-01 11:00:00', '2024-03-01 10:00:00'),

-- tx7 : virement Kofi reçu
(9, 1, 7,
 'Virement reçu — TXN-20240301-AM2KF001',
 'Vous avez reçu 50 000 XOF d Amina DIALLO.',
 'transaction_recue', 1, '2024-03-01 11:00:00', '2024-03-01 10:00:00'),

-- tx8 : virement échoué Fatou
(10, 4, 8,
 'Virement échoué — TXN-20240310-FAIL0001',
 'Votre virement de 500 000 XOF a échoué : solde insuffisant.',
 'echec_transaction', 1, '2024-03-10 17:00:00', '2024-03-10 16:00:00'),

-- tx9 : bonus Amina
(11, 2, 9,
 'Crédit reçu — ADM-20240320-AM000002',
 'Bonus de bienvenue de 300 000 XOF crédité sur votre wallet.',
 'credit_admin', 1, '2024-03-20 11:00:00', '2024-03-20 10:00:00'),

-- tx10 : crédit mensuel Kofi
(12, 1, 10,
 'Crédit reçu — ADM-20240401-KF000002',
 'Crédit mensuel de 750 000 XOF ajouté à votre wallet.',
 'credit_admin', 1, '2024-04-01 09:00:00', '2024-04-01 08:00:00'),

-- tx11 : crédit complémentaire Amina
(13, 2, 11,
 'Crédit reçu — ADM-20240405-AM000003',
 'Crédit complémentaire de 250 500 XOF ajouté à votre wallet.',
 'credit_admin', 1, '2024-04-05 10:30:00', '2024-04-05 09:30:00'),

-- tx12 : crédit Fatou
(14, 4, 12,
 'Crédit reçu — ADM-20240501-FT000002',
 'Crédit complémentaire de 95 000 XOF ajouté à votre wallet.',
 'credit_admin', 0, NULL, '2024-05-01 08:00:00'),

-- tx13 : Kofi envoyé
(15, 1, 13,
 'Virement envoyé — TXN-20250410-KF2FT001',
 'Vous avez envoyé 25 000 XOF à Fatou SOW.',
 'transaction_envoyee', 0, NULL, '2025-04-10 15:00:00'),

-- tx13 : Fatou reçu
(16, 4, 13,
 'Virement reçu — TXN-20250410-KF2FT001',
 'Vous avez reçu 25 000 XOF de Kofi MENSAH.',
 'transaction_recue', 0, NULL, '2025-04-10 15:00:00'),

-- tx14 : palier 1 David (notification envoi)
(17, 5, 14,
 'Palier 1/4 validé — TEC-20250414-DV2PI01',
 'Palier 1/4 de 125 EUR exécuté. Contactez l administrateur pour le code du palier 2/4.',
 'transaction_envoyee', 0, NULL, '2025-04-14 10:00:00'),

-- tx14 : palier 1 Pierre (notification réception)
(18, 3, 14,
 'Virement reçu — TXN-20250414-DV2PI-P1',
 'Vous avez reçu 125 EUR de David MARTIN (palier 1/4).',
 'transaction_recue', 0, NULL, '2025-04-14 10:00:00');

SET FOREIGN_KEY_CHECKS = 1;

-- ================================================================
--  VÉRIFICATIONS RAPIDES (à exécuter après insertion)
-- ================================================================
-- SELECT id, numero_compte, solde, solde_bloque, statut FROM wallets;
-- SELECT COUNT(*) AS nb_tx FROM transactions;
-- SELECT COUNT(*) AS nb_notifs FROM notifications;
-- SELECT COUNT(*) AS nb_hist FROM historique_solde;
-- SELECT * FROM v_transferts_en_cours;
-- SELECT * FROM v_equipe;
-- ================================================================
-- FIN DES DONNÉES DE TEST BANKPLUS v3.0
-- ================================================================