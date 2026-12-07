# Installatie fase 1
PHP 8.1+ met PDO MySQL en fileinfo, MariaDB/MySQL. Gebruik HTTPS. Maak een aparte database en databasegebruiker; importeer schema.sql via phpMyAdmin. Maak naast de documentroot (niet erin) de map family-private en config.php met:
```php
<?php
return ['dsn'=>'mysql:host=localhost;dbname=DATABASE;charset=utf8mb4','user'=>'GEBRUIKER','password'=>'WACHTWOORD','public_cover'=>false];
```
Beperk bestandsrechten. Zet nooit echte gegevens in Git. Maak eerste admin via phpMyAdmin met een hash gegenereerd via PHP CLI: `php -r 'echo password_hash(trim(fgets(STDIN)), PASSWORD_DEFAULT), PHP_EOL;'`. Typ een uniek tijdelijk wachtwoord via stdin (niet in de opdrachtregel). INSERT INTO members(name,email,password_hash,role,must_change) VALUES ('NAAM','EMAIL','HASH','admin',1); Gebruik echte gegevens uitsluitend in de database. Eerste login verplicht nieuw wachtwoord.
Optionele loginfoto: plaats cover.jpg in family-private en zet public_cover alleen true als de familie instemt met publieke zichtbaarheid van precies deze foto. Andere foto's worden nooit publiek getoond.
Controleer dat family-private niet onder de webroot van enig domein valt. Test login, verlopen sessies, reset, toegangscontrole, thema's en uploads vóór familieleden uit te nodigen. Fase 2 en 3 volgen later.
