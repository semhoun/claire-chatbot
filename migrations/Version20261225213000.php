<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use App\Services\AvatarLibrary;
use App\Services\LegacyAvatarImporter;
use App\Services\RagUrlFetcher;
use App\Services\RagUrlTransport;

final class Version20261225213000 extends BaseMigration
{
    private ?string $retryMarker = null;
    private bool $droppingLegacyColumn = false;

    public function getDescription(): string
    {
        return 'Verify and import agent portraits into the local avatar library and remove addon.avatar';
    }

    public function up(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $mysql = $this->isMySqlPlatform($platform);
        $text = $mysql ? 'LONGTEXT' : 'TEXT';
        $addon = $this->connection->createSchemaManager()->introspectTable('addon');

        // MySQL commits DDL independently of the migration version record.
        if (! $addon->hasColumn('avatar')) {
            if ($mysql) {
                $this->retryMarker = bin2hex(random_bytes(16));
                $this->addSql("SET @claire_avatar_import = '{$this->retryMarker}'");
            }
            return;
        }
        $this->droppingLegacyColumn = true;

        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS avatar (
                id VARCHAR(32) NOT NULL PRIMARY KEY,
                fingerprint VARCHAR(64) NOT NULL UNIQUE,
                name VARCHAR(255) NOT NULL,
                mime VARCHAR(32) NOT NULL,
                size_bytes INTEGER NOT NULL,
                width INTEGER NOT NULL,
                height INTEGER NOT NULL
            )
            SQL);
        if (! $addon->hasColumn('avatar_id')) {
            $reference = $mysql ? '' : ' REFERENCES avatar(id) ON DELETE RESTRICT';
            $this->addSql("ALTER TABLE addon ADD COLUMN avatar_id VARCHAR(32)$reference");
        }
        if (! $addon->hasIndex('idx_addon_avatar')) {
            $this->addSql('CREATE INDEX idx_addon_avatar ON addon (avatar_id)');
        }
        if ($mysql && ! $addon->hasForeignKey('fk_addon_avatar')) {
            $this->addSql(<<<'SQL'
                ALTER TABLE addon ADD CONSTRAINT fk_addon_avatar
                FOREIGN KEY (avatar_id) REFERENCES avatar(id) ON DELETE RESTRICT
                SQL);
        }
        $this->addSql(<<<SQL
            CREATE TABLE IF NOT EXISTS avatar_import_pending (
                addon_id VARCHAR(32) NOT NULL PRIMARY KEY,
                source $text NOT NULL,
                FOREIGN KEY (addon_id) REFERENCES addon(id) ON DELETE CASCADE
            )
            SQL);

        // Unlike <> '', byte length retains whitespace even under PAD SPACE collations.
        $length = $this->isSqlitePlatform($platform) ? 'length(CAST(a.avatar AS BLOB))' : 'octet_length(a.avatar)';
        $this->addSql(<<<SQL
            INSERT INTO avatar_import_pending (addon_id, source)
            SELECT a.id, a.avatar FROM addon a
            LEFT JOIN avatar_import_pending p ON p.addon_id = a.id
            WHERE $length > 0 AND p.addon_id IS NULL
            SQL);

        // Compare in the engine, ignoring case-insensitive and space-padding collations.
        $bytes = match (true) {
            $mysql => 'CAST(%s AS BINARY)',
            $this->isPostgreSqlPlatform($platform) => '%s COLLATE "C"',
            default => 'CAST(%s AS BLOB)',
        };
        $sameId = sprintf($bytes, 'a.id') . ' = ' . sprintf($bytes, 'p.addon_id');
        $sameSource = sprintf($bytes, 'a.avatar') . ' = ' . sprintf($bytes, 'p.source');
        $wrongFamily = sprintf($bytes, 'a.family') . ' <> ' . sprintf($bytes, "'brain'");

        // A duplicate key aborts even in non-strict MySQL. Reset the connection-local
        // guard on retries, including interruptions immediately before its removal.
        $this->addSql('CREATE TEMPORARY TABLE IF NOT EXISTS avatar_copy_mismatch (id INTEGER PRIMARY KEY)');
        $this->addSql('DELETE FROM avatar_copy_mismatch');
        $this->addSql(<<<SQL
            INSERT INTO avatar_copy_mismatch (id)
            SELECT 1 UNION ALL SELECT 1 WHERE
                (SELECT COUNT(*) FROM addon a WHERE $length > 0) <> (SELECT COUNT(*) FROM avatar_import_pending)
                OR EXISTS (
                    SELECT 1 FROM addon a LEFT JOIN avatar_import_pending p ON p.addon_id = a.id
                    WHERE $length > 0 AND (
                        $wrongFamily OR p.addon_id IS NULL OR NOT ($sameId AND $sameSource)
                    )
                )
            SQL);
        $this->addSql($mysql ? 'DROP TEMPORARY TABLE avatar_copy_mismatch' : 'DROP TABLE avatar_copy_mismatch');
        $this->addSql('ALTER TABLE addon DROP COLUMN avatar');
    }

    public function postUp(Schema $schema): void
    {
        // Doctrine calls postUp even on dry runs. Require proof the queued SQL ran.
        if ($this->droppingLegacyColumn) {
            if ($this->sm->introspectTable('addon')->hasColumn('avatar')) {
                return;
            }
        } elseif ($this->retryMarker === null
            || $this->connection->fetchOne('SELECT @claire_avatar_import') !== $this->retryMarker) {
            return;
        }

        $importer = new LegacyAvatarImporter(
            $this->connection,
            new AvatarLibrary($this->connection),
            new RagUrlFetcher(new RagUrlTransport()),
            self::THANOS_PNG_BASE64,
        );
        $importer->run(function (string $message, bool $warning): void {
            if ($warning) {
                $this->warnIf(true, $message);
            } else {
                $this->write($message);
            }
        });
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Restore the database and avatar volume together.');
    }

    public const string THANOS_PNG_BASE64 = <<<'PNG'
        iVBORw0KGgoAAAANSUhEUgAAAQAAAAEACAYAAABccqhmAAAiy0lEQVR4nO2df2xU15XHzx1jnKTYxmAQ2GFjR01CkgYPVaBqSxtD
        pa7C7gYjbUqltI2jZqUmrTawaqruH21M+8d2Q7VxVmrSP1LFNI3UJCvhZLtE+0fAKHSjQlXGTkNIUsVDYQwCgw0GAnY8b895Zsx4
        MjPvvZn34577zkd6zH1D6zgv73zv+XXvVSCwZ0lrMmkp1ZiF6SRkYSF+BaBgoQUqiaNrWFYnuEGpAchDgZUCC8ZxiH+VSCul0sqy
        zp3OpFL4lcAYEQAmkJFnE3CTNZ1N2oaNBo4WnUTDxM8IUSQMKoW/xzgJhapJpBJZOCriwAMRAA1pvnH1PdnsdCco1WYBJHHmTuLX
        /FAqpQBS+PunE4magdHjh/bht4JGKLyECGlrSy6cmIZ7rGy2057Z3brpXMHwwvYUEomB+hrYl06nxvFbISJEACLAnuGt6S40+E40
        +CR+FV9sL8EaSKiafvEQwkfhJQTMsrZk29QUoNFbXaBwho86btcVBeNgKRQD1V9bC/tOplNpEAJFBCAgyOgnP85usizVHftZvlIU
        egfK6muYl9gpoUIwiAD4iB3PT8Eme6YHugT/UP3kGdTXwqsiBv4hAuADzTcmO9HoH7QsqxuEwFFK9aEY7Bw9nhoAoSpEACpk1sXP
        qq0427eBEAEqrRJWr4QIlSMC4BFqyJkG6zGZ7fWCvIIaUE9LA5I3RABcQm7+tGU9gQm9ThD0RamBGqW2S3jgDhEABxa3Jh/E+L5H
        3HxuqDTmCXrOZFI78UYogcJLKIIYvimIEJRD4SXkIYZvKiIExVB4CYgd42et58XwDUepFOYItkmOYIbYCwCV865MoeFLci9mqP66
        +Wpb3NuNYysA1LV3fjL7mAXQA0JsQQPoaZifeDqufQT47x8/7Dgfsr2yKEewUTCegMTWOOYHFF6xQdx9oSxKDdTVqofiFBbERgAW
        tax6wlKwVWZ9oSzoDSgLes+ODG3HO+NReBkNte5+DPasn8RbQXCHUql5oB4yvbXYaAGwZ31M8oAgVAgaSI/J3oDCyzgk1hd8xeDc
        gHECsHhFsiubzaLxS6wv+IjCSkEi8dCZY6l+vDMGYwTArutPWU/JMl0hSGjZcUOt2mZK34ARAnDV5d+FLn8SbwUhWJRKYUiw2YSQ
        gL0AiMsvRIIyIyRgLQCS5ReiBg2IdZVA4cUOivfPTWKWX3beFTSAc16AnQDYxj9l7ZV4X9AKpVKNtWo9NxFgJQB2V5+FyT5Zsy9o
        iUrPU2ozp+5BNgJgb9hhZTHTL8k+QWMUjNeoxGYuG46wEIDFrcnurJXFmF8QeJBQWCHIpPpAc7QXADF+gSscREBrARDjF7ijuwho
        KwBi/IIp6CwCWgrAotaO5y3p6RcMQinoPZsZ2oZDrdBOAGTmF0xFR09AKwEQ4xdMRzcR0EYAxPj9obl+JdRftxyWLLgN7+j+Npg/
        rx5H12i4rgX/N604usbE5QycvzyCo2tMfjwBoxPv4Qjg9IX38H9zAu+P4J1QDTqJgBYCIMbvndamu6EZjbwejZmMvJhRB0VOLEgc
        JugTxSEz9kf8G8EtuohA5AJgd/hls3txKJSBDL514d3QYn+uwW/0IzN+EEZQCDLjeOGnUJ6aRGJ91B2DkQqA3dsPaPzS3vsJOBi8
        EyIIDigYnweJ9VGuHYhMAOxVfZPWIVnYcw2K31cu+wdYufw+qJvXgN+Yw5WPz8ORE6/BkZP/jaGD5BGuodKN89XqqFYRRiIAtvHL
        kl6bhutboL15vW30zQtW4jfmM3rhiC0Gw6N74fxHcxOPsURFt5Q4EgFoaunYhTN/Fw5jSV1tvW30Ny9Zj58b8Jv4Mjy6Bz48vRc/
        98KVqQn8Jq6o/rGRwc04CJXQBWBRy6oeC+AJHMYOMvyOGx+AVSseMM7FrxYKEYaOvQiDx1+MrRCgMW4/OzLUAyGC/8zwsDfwnM7i
        7B8vwjT88StpmMpeglOX3oHJ6Uv2fSH03eT0RRxdY37Np2BhXRsUQt/Nr7kBlt5wJ9QmbrDvgyTuQpCoSWwOc6PR0ARgZuvu7CGI
        Ucaf4vs1bd+BdnT1/TZ8MuJTlw7DxanT9vji1Cm8TuPfBM+napfgtdQWAxovveEOe+wnJATDGBocTP8yXnkCBeN1tYnVYW05HooA
        xC3plzP8lcs34Z0/kJGTwZ/Gmf3UR4c/MYNHDXkQS6+/A5agp+C3IBw58Wq8hECFlxQMRQDitLpvbft3fHH1yY3PXDgAmYmDWhq8
        EzlBaK1fA20NnVAt5BEcHP4lDGJ4EAeUUn1nM4MP4TBQFF6BEpe4v7VpDay75ftVl/IyFw7OXtyMvhQkBq0L1sxe1UAlxP0f/Bwy
        YwfxzmzCyAcEKgBxiPspwbfu049X5e6Tez98bh+kzw8YY/SlIDEgj6C98Z6qwgQKC/b/ZQcYnShUwecDAhWAptYOivs7wVA60NVf
        gy5/pe7+aXTt/zz6Csb27+Bd/KDKwmea74clGCpUQizCAqUGxjKD63EUCAqvQDC53k+z/r13PVVxjz7N9GT4YWXtdafpuja4tWmj
        7RlUAq05eP3tbcZ6A2ikgfUH4M/2H3uRj4Wuv4FQrH/vXf9R0awvhl8eKimSR1CJEJA38Prb/2JsbmCeSqwOYtFQIAKArj/G/eaV
        /CjDv6b9ERx5gxJ6h071ieG7hIRg9dLuihKGB4efhQMYFhiHUikMBVbjyFd8FwATXf9KXX4y+AMnn4ltjF8tlCNYu+xRWxC8YGpI
        gMbqeyiAP9M/TMz637xkA2y4fbtnl/+dM6/Y7r5QHVQ1oPzAnYvvxzv3GBkSKP+rAr4KALr+RmX9b8fS3obbf4Ij91Bm/w8nfmHP
        /oJ/kBfwueXf9Vwx2PPuj+FdLBkag89VAYWXL5i2r9+6Wx7HMt83cOQO6tyjOH/43AAIwdHe2GnnB2hhklsGj/0G9n+wA0dm4Od+
        gr4IwEyvf3bYFNf/Kzjre2nsoUYeivXHLqdBCB4qG1JuwEsjETUOvYHegBFgKNBYm2j3Y62ALwJgSuKPkn1eu/qotHfo1E7jO/h0
        g3IDq5c+6KlkSCJgSvcgGq4vCUH8OdVhJ/4mcfZnDhl/1+rnXPfyi8uvB15DAlpL0H/oYSNEoG5+or3ahGDVAmBC4s+r8YvLrxde
        QwJzRKD6bcSqEgAT9vSvxPj3HtsuLr9mUEiwfsUTsROBas8WqEoAmlo6hoHxtt5ejV/ifb0hEfCSFzBCBKosCyq8KsKEsp+XbD8Z
        /x9OPIMjQXc+t/xR1yJAiUHu1YFqyoIVCwD32V+M32ziJQIqjbmAdhx4RuHlGe6z/5du/QGsuvEBHDlDyT7J9POEKgSUHHTD0PEX
        4c33n8QRTyr1AioSAM6zv5f2XjF+/ngRAd5tw5V5AQovT3Ce/WlhD63qc4MYvzl4EQFKCnJdQFSJF+BZALjO/rRV99fWvORqVZ/E
        /ObhNidAqwhfeGsj08qAdy9A4eUaznX/rs8+52o9vxi/ubgVAdpPoP9PD+OIH177AjwJANeuv7XtjwBt3umEGL/5uBUB2mz0wPCz
        OGKGx74AhZcruO7zR3v4UbOPE9LhFw+oWchtxyDXfICX/QNdC8Ci1lV9lgUP4pAN1On3zc/vdoz7xfjjhVsR4JoPUAp2ns0MdYML
        XAkA1xV/buJ+WtW391iPLOyJGbSAaP2KHsdVhFzzAY3zE01u9gtwJQCLWpNbLSv7FA7ZQLv50K4+Tki5L764LQ/SbkK0qxAnlEps
        O5tJ9eKwLK4EgFvpz63rL0k/wU1SkGco4K4kqPAqC8fS31fu+CmsXHYfjkojcb9AuM0HHDn5Grxx+Ec44oObkqCjAHBL/rnJ+nOL
        +9cl78GrE25a1gY3XPcp/EZfLl2+CEdPpmE/vnf7U/vwG/1xmw/gVhVwkwxUeJXE3uxzMjuGQzZsWfuS4/p+LnE/Gfs/f/37cHvb
        nXjHj3fT78B//vbntijojpt8AO0f8NKBLTjig1MysKwAcOv7d9PwQ/v27/lrD3Dgh91PsDX+HCQCP+vbjiP92fA3PY7nDnBLCDqt
        D1B4lYRT55/bXv/fffhdFod2fAld/oe7HsURf57rfwbexJBAd+jwkb+/+Rc4Kg0lBF8+uAXOfzSCdyx4dWxkqAs/i1JSALjV/t0k
        /jgd1/Wv3T2wsu0OHPHnSPow/FtfD3CATid2OoaMW0KwXBhQUgA41f5p9v/m51/HUWlo1qfZnwvP/vB5OwdgApQDeORnD+FIf6gq
        8NWbnrS9gXK88Na9bLyAcj0BCq+ioPt/CN3/JA61x83sTyU/Tqf07ux5Gf80hwd7voZ/8oBOJabSYDlY7SCkSh8tXlQAOLn/bpp+
        6Hz+/ZkdOOKDCEC0rGt9HFoXrMFRcSgX8MJbfJqDSh0iUlQAOGX/3WT+yfWnEIATO3tEAKKEQgCnhCCnJcOlqgFFBaCpZVU/fmzC
        S2vczP5c231FAKLHqU2YmRdQtBpQXABaV42Bpf9Jv6bO/sTOHhGAqDHKC1AwPpYZasLRHD4hAFx6/02e/QkRAD0wyQsotjbgEwKw
        qHVVr2XBYzjUGjfbe3Od/YmdPd4EIGwD0/338wtaJ0BlwXJw2U5cKXj6bGZoKw5n+YQAcCn/bVzVC+3N63FUHE4tv8XQ3cB0//38
        xKlFeHh0L+yea1d6olSqsByo8JqFy+IfN40/3Or+hehuYLr/fn7ipi+AS2NQYVfgHAFYvCLZlZ3O7sKh1jjt9kNr/f83/QMc8UV3
        A9P99/Obv217suyeAVwWCSVqEpvPHEv149BmjgBwif+dlvzSEd7vj/0Pjviiu4Hp/vv5za1Nf2cfPV4KLkuFVUEeYI4AYPlvAMt/
        9+BQW5rrV8KWNS/hqDS7/vIQ+51+dDcw3X8/v6E1Aps//TyOSvPSwS0wOnEERxqjYB+WAzvhKnMFoGWVhR9a43SyL8e232LobmC6
        /35B4NQezGV9wNjI0Kzdzw641P8f/vKbZWv/XHb7cUJ3A9P99wsCp12DJi5n4Nf/txFHepPfDzArAItaVvVYAE/gUFuc9vujvf6o
        9h+1+89pDz/doaXER0+mYT++r1HvMegmDOCwb6AC2H52ZKgHEBzPgAnAPkwAPohDbXFq/Y2684+MnfMefrpD24tFvcegU2cgh9Zg
        TATObhY6KwAcGoA2f/ZX0LLwbhwV5/eZHXAccwBRYcIefrpDIhDlHoM3Yg7gi5gLKMXI+B9h15++jSONyWsIUnjZcEgAfnfDIP5Z
        miiz/ybt4ac7Ue4x6CYM+MWeDvxTb3KJQPsPDif/OsX/UTf/mLSHn+5EvcegU1MQhzxA7gRhWwA4dAA6xf/vj+2GQ6f6ICpM2sNP
        dygHEOUeg6uXdsOtTRtxVBwOeYBcR6DCMYsKgO7xv9eymFAdUZYVTcgDoOHblQD8tOP/fvzYhJe26Bz/EyIA4RKlABiSB7B3CJoR
        AM1bgHWP/wkRgHCJUgAI9nmAqy3BOQEYQwFYiEMtcVr9F3X8T4gAhEvUAuDUD6D96kAF4ygATTMCoHkJ0Kn/X4fVfyIA4RK1ADit
        DuSwLgBDAKU4lACdEoA6bP4hAhAuUQuA0yYhHBKBVApUHBYBfesLu6H+ulYcFYf6/6Pe+8+rAET9AusGt+fntGMwh4VBtChIcTgD
        0KkC8NJ70b4MBLcXWDc4Pr8tt5X/nXWvBNBhIUr3HgCnDUB0qAAQHF9gneD4/JwqAbpvEIIJwO3aC8DNSzbAvXc9haPi6LL7L8cX
        WCc4Pj+n3YJ1LwXOCIDmy4CdWoB1OfOf4wusExyf32ea74c7F9+Po+Lo3hKsFDytmjRvAnISAB1KgATHF1gnOD4/p1Kg7gKALsA+
        7QXA6QAQHUqABMcXWCc4Pj+nUuCRk6/BG4d/hCNN4SAAHHoACI4vsE5wfH5OAqB9L4AIgH9wfIF1guPzM0MANG8DFgGIBxyfnwEC
        MC4C4BMcX2Cd4Pj82AsAor0AOLUBR70PQA6OL7BOcHx+TvsCcGgH1l4AOLQBExxfYJ3g+vy4twOLAPgE1xdYF7g+PxGAgBEBiAdc
        n58IQMCIAMQDrs9PBCBgvvWF1zEJ2IKj4sQhCZh/1iBR7Vl5Ov68IJ9fUDgnAUcwCXgvjvRFewGIcxmQzhkod9YgHZPl5aw8nX9e
        EM8vaKQMGAJxFgA3Zw2Skbk9K0/nnxfE8wsa9gKg1DnV1NqRAsvqwFstiasAeDlrsH/gFdiFVzl0/3l+P78w4C8A1AosawF8we8X
        2MtZg27OytP95/n9/MJABCAE4roc2MtZgxRjO52Vp/vP8/v5hYGTAMhyYB+I64Ygz/6wDw3sBhw5c+nyJTSwbiiH7j/P7+cXBkZs
        CCJbgvmD3y+w3y627j/P7+cXBkZsCSabgvqD3y+w30k23X+e388vDJw2BX397W3w4ek9ONITZW8KqrkAxHlbcDezrJvZNYfOPy+I
        5xc0ZmwLLgeD+EIQLzAl2R77+uMljYyM6+nf7sAY+yLeOaPzzwvi+QUN9zZg+2AQHkeDlW8HNv1oMHK31+H1N1dbbf96Mg37UwPw
        Jl6VoOPPC/L5BYHz0WD6twHbR4PJ4aD+wO0F1g1uz8+pBKh9DwBiHw6Kn3I8uA9we4F1g9vzcyoBsjkeHD+hqbVjHCyrEYda0rHi
        G7DulsdxVJz3x3ajCPRBlHB7gXWD2/P73PJHoa2hE0qx/4MdMHjsNzjSFKXOjWUGF14VgFVaNwO1Nq2BrtXP4ag4OlQCuL3AusHt
        +TlVAHQ/FxBLAPvGMkOdMwLQsqofPzbhpS1OlYCo9wXg9gLrBqfn57QPAKF7BQB5FUOALlsAdO8FIJwSgb/P7IDjF6JTXE4vsI5w
        en43LlgDX2x9HEfF4ZAARMPffnZkqAc/ARavSHZlp7O7cKgtTi3BUecBOL3AOsLp+a1e2g23Nm3EUXF0bwEmEjWJzWeOpfptAeBQ
        CtQ9D8DpBdYRTs+PffyPUAnwdCaVsgWAwDyAhR9ao3MegNMLrCNcnp8h8b9dAsQPsP8gsBSYwlKg1r+5znkALi+wrnB5fibE/2j1
        dgUAkFkB0H1ZMOGUB0ifH4A/nHgGR+HD5QXWFS7Pz6n+zyH+Vwp2ns0MdQNyTQAYVAKc8gBT2Yvwuw+/F0kYwOUF1hUOz8+N+88h
        /kejtysAgOB4Bg6Lgoh/+vJ+mD+vHkfFOXDyGRg+NwBhw+EF1hkOz6+9sRPWLnsUR8XhsACIoEVAo8dTA4DMCgDBIRHotC4ggzmA
        /ZgLCBsOL7DOcHh+6zD2b8UcQCk49P8TuQQgMTsgdG8JJpw2CCGiqAZweIF1Rvfn58b9130DEJu8BCAxRwAwEdiLicDHcKg1W9a+
        DM0LbsNRcaJYHaj7C6w7uj8/p9V/oxfeg5cOhPs7VQImAJ/GBOBWHNrMEQAOHYGE0+rAKJqCdH+BdUf35+fU/KP96r+r5DoAcWgz
        RwDa2pILz01mx3CoNQ3Xt8A3P/86jkoT9iYhur/AuqPz83Pa/IN44a174fxHIzjSm8b5iaZ0OjWOQ5s5AkBwaAginA4MIeMnEQgL
        nV9gDuj8/Mj4SQRKMTy6F3Zf86r1RanBscxgEkezKLzmwCUPcPvyTbDh9p/gqDRh7hWo8wvMAV2fX9N1bfDVm57EUWn2vPtjePfE
        qzjSG1UQ/xOfEAAu/QB1tfXwLQwDyvUEhNkZ6PUFFqojLAFw6vyb/HgCfo3u/5WpCbzTm/z6f45PCACBYcA4hgGNONQap9ZgIiwv
        QAQgXMIQAKedfwkOrb82amYLMBzNobgAMNghiNDJCxABCJcwBMCk2R+xdwDCzzkUFYDFrcnurJV9Hofao4sXIAIQLkELgFGzP0KH
        gJzJpPqggKICsKwt2XZlMjuMQ+1x4wVkLhyA/Zmf4yg4RADCJWgBWNf6fWhdsBZHxWE2+0Pd/ET7yXQqDQUUFQAC8wApzAN04FB7
        vnLHT2HlsvtwVBoqCVJpMChEAMIlSAGgkh+V/srBpe/fpkj5L0dJAeBwZmAON41BF6dOYSjwPRwFg5fz8oXquHT5Ejzys24IAur5
        /+pN/44hwFK8Kw2Xxh+ilPtPlBQATmEA4cYLeOfMK/Dn0Vdw5D9uTsoV/IEOHXVz4nAlOJ35Txw5+Rq8cfhHOOJBYfdfPiUFgOBS
        DSDIC9iy5uWyuQAiqIQgHZD5cNejOBKC5rn+ZzwdPOoWN4k/brE/UjT7n6OsAHCqBhBOi4QIygNQPiAIxAsIniBnf4r7Kf4vB5dF
        PznKuf+EwqskXBYH5eO0VJgIatcgp/Pyheog43/6tzswB3AR7/zFabcfgsuS33zKuf9EWQEgFjHYLDQfp30DCdo7kLyAsctpCAIK
        B9bhReflS2KwOijh99eTadifGgjE7Seo359m/9rEp/CuNBz2+8tH5W3+WQpHAeCyNiAfNwlB2jOARCDsnYMEvaCsPxn/wro2KAe3
        xB9RrPe/EEcBIJpaOtIA1k3ABDfNQcTw+QE4EEKbsKAva5c/Cu0NnVAOhok/RB0dGxlsAwdcCQCnnoAcbhKCRFD5AEF/3MT9BLfE
        H6FUYtvZTKoXh2VxJQAck4GE00lCRND5AEFP3Mb9LE76KYJT8i+HKwEguCUDCbehgOQD4oXbuJ+n649G7SL5l8O1AHA4QbgYbqoC
        hIhAPHBr/AS3rH+OUgt/iuFaAAgO5wYUw82SYUKSgubjtMovB6elvnMo2PffCU8CwLEkmMNNPoAYPi8iYCpuMv4E17ifcFP6y8eT
        ABDcSoI53OYDCBEB83Br/Fzj/hmUq9JfPp4FgNv6gHzc5gMIKQ+ag9tyH8E17iec+v6L4VkACK5eAOFmO/EcIgL88WL8XLb3Lo73
        2Z+oSAA4ewGE0wnD+YgI8MWL8bPa4acIlcz+REUCQHD2Agg36wVySE6AH25jfoJjn/9cKpv9iYoFgLsXQIgImEm8jL/y2Z+oWAAI
        7l4AVQa6Vv/Kcf+AHCQCqVM7pVlIU6jJZ+2yR1zV+Qla399/6NtMM/5X8Vj3L6QqAeDcF5DDqwhIx6CekPG77fAjjDB+xGvdv5Cq
        BIDg2h2YTyUiQMlBWUCkB7Swh5J9cTN+pOx+f26oWgC47R5cCq8iQKsID2E4IBWCaKFM/+qlDzqu6sthkPGDl57/UlQtAMSillU9
        FsATOGQNicC6W37gOjFISF4gGsjlT6Lhu032EZTw2//Bk0YYPxru9rMjQz1QJfhzqsfeL2DKSgODE4Xd4KU6QEhIEC5eXX6CjJ97
        tn8Wpc411qo2N+v9nfBFAAgTyoL5eGkWIiQkCAevLj/BvcmnkGrKfoX4JgCECQnBfLy0DeegcwfIGwji8JE4Q4d20KzvtG9/Ibzb
        e4tQZdmvEF8FwE4ITll0qKgRoQBBC4g23vWUq1WE+dAxZO+P7ZbcQJVQrH9r00bH47oKoVV9u9/exnZhT1GUOldXq5LVJv7y8VUA
        CFMSgvlQcnDjXb2u9hPIhw4kPXDyWdsrELxDsz019jgd1FkIreff/fZWMCHZlw8aqy+Jv3zwZ/oPp6PFveB2Z6FCMhcO2PkBCQvc
        Qe4+xfluO/ryYbuTjxNljviuhkAEgOv+gW6oNCQgqGT4zugrIgQlIMO/s/l+T6W9HEa6/HnMU4nVpzOpFA59JRABIEwMBXJUGhLk
        ICH4APMDUjacgcp6t2CcX4nhE6a6/DnQSH13/XPgzw4O06oChdDhI2sxJKjEGyAoN/DOmf+yP+MIxfh3Lv5H+7MSaNY/gC4/t0M7
        POFz1r+QQAXAxKpAIeQNeO0eLIQaiah/IH1+n/FVA8rqtzXcY9fzvTTyFEKNPaZ09ZUkgKx/IYEKALF4RbIrO53dhUOjodwAHUXm
        di1BKShhmLlwEK8/GiMGZPStC+7Gaw1ea/GbyqFefjqqy9RYP59ETWLzmWOpfhwGRuACQHA8VahSqg0L8qFcQWbiIJz+6DA7MSCj
        X3L9HdBav6bi2D6fWLj7eSgPp/tUQygCcHWtAOYDzCsNFqPh+hYsFz5SVVhQCIUJlCs4demwloKQM/ilN9B1Z1XufSGxcPfzwZJf
        Y63q9KPX34lQBICIQz6gkJwQ3Ny83hePIJ+cIFBJkcb0SVcYULmOLjLyhZjBb6JPvPyEZnwyfJrxz380gt/EhBDi/nxCEwAiLvmA
        QihR2HHjNzA8eMB3ISiExIC8g5yXQPeFjF85av9dPjSDL6y7CUdzWVjXZv8dze70SfdBQoY/eOxFGDz+G4jNjJ9HtTv8eCVUASBM
        7g9wIkwh4EbcDZ9AYwys3l8K/GeGT1PLqn782IRXLCEhuLl5A7QvWQ/tGB7EmeHRvTB8ei98OLontoZPqJCSfoUovEInbknBclCe
        oB3FYOXy+6ouIXKBSnlHTryGxr8nXvF9KUJM+hUSiQAQtghMYlKQ8bbiftNcvxJuRyEgr6D+uhb8xhwmLo+gwe+Fd9HwRyeO4DfC
        DOpo43yVjML4icgEgLAXDYHtCTTirZAHNRa1LrwbP++ueM1B1FCPfmYML/vzIH4jzAEz/vNAdQaxyMctkQoAYcLZAmHAQRDE4L0R
        1Ao/L0QuAIRp+wmGAQkC5Qwoh0CfFDLQFQbkztNFsTzF8PQpBu8NP/f1qwYtBIAQEfAHyiM0oBCQKBDN9bdBXUHJkYSCrnzIoOnK
        5wqW5kYn3sPRTOLuPP69xO/Vo4vxE9oIACEiIJiOTsZPaCUAhIiAYCq6GT+hnQAQcVo9KMQDNLTQu/zcgL+XnognIJiCjjN/Dm0F
        gBARELijs/ETWgsAISIgcEV34ye0FwBCREDgBgfjJ1gIAGF3DFpWP0jbsKAzGrT3eoGNABD22gESAVlAJGiJOjpPqS4uxk+wEgDC
        XkUoS4kF3YhwSW81sBMAwhaByWwfxHhTEUEflIKdDbWJrdyMn2ApADnivL2YoAdoQFo2+LgFf3/e2BuNZq0+DAka8VYQwgGTfTUY
        74e5gWcQsBcA4uqW41Qh6MBbQQgWjPfralVXWFt3B4kRAkBQXuD8VLZX1hAIQaIYx/vFMEYAckhIIAQCuvyJhOoO+qy+sDFOAIiZ
        kACrBAYfTS6EiIJ9dbWJbhNc/kKMFIAcUiUQqgUNhHWW3wn89zMbu3sQ7JCgA28FwR2Y6JsHqptTV18lGC8AOWxvQKmtKASNeCsI
        xcFYX1lWr8mzfj6xEQBCcgNCWQyO9UsRKwHIYS8vBqtXvAHBBmf9BKitHJbv+k0sBYCw+wYms1stSRLGGjSA7Q3zE72m1PW9gv/+
        8cYOCyazvTjchJcQH16tm5/YGid3vxixF4AcVzccobCgA28FU8E4v0Ylerj38PuFCEABdn7AsnpANh0xDHU0oVRPHOP8cogAlECE
        wBTE8MshAuCACAFXxPDdIALgkpkcQbZHegg0R2J8T4gAeIRai6cBy4ey7FgrlIKd82sTPXHP6ntFBKBC7D6CKei2LGsrSHgQEeqo
        Uqq3oRb64lrHrxYRAB+g8CBrZVEMxCsIA4WzfUIl+sTNrx4RAB8hr2BiCrpQDLrwdhNegn+8ikbfX18L/TLb+4cIQECQGNghAljd
        IM1FlaHUYAJUrxh9cIgAhAC1G09NAYUJXfhSd6IgNOLXQiFKncNnM0AzfW0tDEhCL3hEACLgas6gywJbDDrwq/iCs7yCGaOXmD58
        RAAihkKFiWnotLLZTgsgCab3GWCdHl+6lEokBuprYEBc+2jB/xaCbtgeAgoC/tdpQy8BRYGplzBj7GmwIJ1Ag5cZXj/wv4/AAWpA
        yiZQEKazSYs8BQUL8T8fiUMj/nV0UNwOVgqNfBxfppSqSaQSWUibvpeeKeB/M4E7JA4WCoJloUBY2TYg6J6EIh+34QXO3PjnLAoN
        G/+/4zhEe0+klYK0wnsxcv78P+CiqGv3hs6ZAAAAAElFTkSuQmCC
        PNG;
}
