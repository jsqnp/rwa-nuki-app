<?php
/*
 * Welche Gruppen in der MiData unter welchen Gruppen liegen können.
 * Damit weiss die App, welche Rollen es in den Untergruppen gibt. Schreibweise wie in role-names.php.
 *
 * Quelle: github.com/hitobito/hitobito_pbs, app/models/group
 */
return [
    'abteilung' => ['biber', 'woelfe', 'pfadi', 'pio', 'abteilungsrover', 'pta', 'elternrat', 'abteilungsgremium', 'internesabteilungsgremium', 'erziehungsberechtigtengremium', 'ehemalige'],
    'abteilungsgremium' => ['abteilungsgremium', 'internesabteilungsgremium'],
    'abteilungsrover' => ['abteilungsrover', 'abteilungsgremium', 'internesabteilungsgremium'],
    'biber' => ['biber', 'abteilungsgremium', 'internesabteilungsgremium'],
    'bund' => ['kantonalverband', 'ausbildungskommission', 'bundesgremium', 'bundeskommission'],
    'bundesgremium' => ['bundesgremium'],
    'bundeskommission' => ['bundeskommission'],
    'ehemalige' => ['ehemalige'],
    'elternrat' => ['abteilungsgremium', 'internesabteilungsgremium'],
    'erziehungsberechtigtengremium' => ['erziehungsberechtigtengremium'],
    'internesabteilungsgremium' => ['internesabteilungsgremium'],
    'interneskantonalesgremium' => ['interneskantonalesgremium'],
    'internesregionalesgremium' => ['internesregionalesgremium'],
    'kantonalekommission' => ['kantonalekommission'],
    'kantonalesgremium' => ['kantonalesgremium', 'interneskantonalesgremium'],
    'kantonalverband' => ['region', 'abteilung', 'kantonalesgremium', 'interneskantonalesgremium', 'kantonalekommission', 'ehemalige'],
    'pfadi' => ['pfadi', 'abteilungsgremium', 'internesabteilungsgremium'],
    'pio' => ['pio', 'abteilungsgremium', 'internesabteilungsgremium'],
    'pta' => ['pta', 'abteilungsgremium', 'internesabteilungsgremium'],
    'region' => ['region', 'abteilung', 'regionalerover', 'regionalesgremium', 'internesregionalesgremium', 'regionalekommission', 'ehemalige'],
    'regionalekommission' => ['regionalekommission'],
    'regionalerover' => ['regionalerover', 'regionalesgremium', 'internesregionalesgremium'],
    'regionalesgremium' => ['regionalesgremium', 'internesregionalesgremium'],
    'root' => ['bund', 'silverscouts'],
    'woelfe' => ['woelfe', 'abteilungsgremium', 'internesabteilungsgremium'],
];
