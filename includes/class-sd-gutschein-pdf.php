<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * SD Gutschein – PDF-Generator
 * Format: DIN Lang Querformat (220 × 110 mm)
 *
 * Schriften:
 *   F1  Helvetica        (Labels, Footer, Gültig bis)
 *   F2  Helvetica-Bold   (GUTSCHEIN-Titel, Betrag, Code)
 *   F4  Caveat-Regular   (Empfänger, Nachricht – Handschrift)
 */
class SD_Gutschein_PDF {

    // DIN Lang Querformat in Punkten
    private const W = 623.62;   // 220 mm
    private const H = 311.81;   // 110 mm

    // Layout-Positionen als Anteil der Seitenhöhe (von Unterkante)
    private const L = [
        'title_y'        => 0.775,
        'accent_y'       => 0.748,

        // Linke Spalte
        'for_label'      => 0.715,
        'recipient_y'    => 0.605,
        'amount_label'   => 0.530,
        'amount_y'       => 0.420,
        'msg_label'      => 0.340,
        'msg_y'          => 0.295,

        // Rechte Spalte – Gesamthöhe
        'right_col_top'  => 0.820,   // Oberkante rechte Spalte (für Trennlinie + Logo)

        // Rechte Spalte – Code-Box (unteres 1/3, mit Abstand zum Footer)
        'box_top'        => 0.378,   // = box_bot + 1/3 * (right_col_top - box_bot)
        'box_bot'        => 0.155,   // Abstand vom Footer-Balken
        'code_label'     => 0.335,   // kurz unterhalb box_top
        'code_y'         => 0.250,   // vertikal zentriert in Code-Box
        'validity_y'     => 0.178,   // kurz über box_bot

        // Footer
        'footer_h'       => 0.118,
    ];

    private $w;
    private $h;
    private $p;
    private $data;
    private $prim;
    private $acc;
    private $objs    = [];
    private $offsets = [];
    private $f1_widths = [];  // Montserrat Regular – für Breitenberechnung
    private $f4_widths = [];  // Allison           – für Breitenberechnung

    // ── Öffentliche API ───────────────────────────────────────────────────────

    public static function generate( array $data ): string {
        return ( new self() )->build( $data, false );
    }

    public static function generate_template(): string {
        return ( new self() )->build( [
            'recipient'     => 'Empfänger Name',
            'amount'        => '50,00 €',
            'code'          => 'XXXX-XXXX-XXXX-XXXX',
            'message'       => 'Persönliche Nachricht',
            'validity'      => 'TT.MM.JJJJ',
            'company'       => 'Firmenname',
            'color_primary' => '#537867',
            'color_accent'  => '#FFBC7D',
            'bg_path'       => '',
            'logo_path'     => '',
        ], true );
    }

    // ── Aufbau ────────────────────────────────────────────────────────────────

    private function build( array $data, bool $tpl ): string {
        $this->w    = self::W;
        $this->h    = self::H;
        $this->p    = 22.0;
        $this->data = $data;
        $this->prim = self::hex2rgb( $data['color_primary'] ?? '#537867' );
        $this->acc  = self::hex2rgb( $data['color_accent']  ?? '#FFBC7D' );

        // Fonts laden
        $fdir      = SD_GUTSCHEIN_DIR . 'assets/fonts/';
        $mont_reg  = $this->load_ttf( $fdir . 'Montserrat-Regular.ttf' );
        $mont_bold = $this->load_ttf( $fdir . 'Montserrat-Bold.ttf' );
        $allison   = $this->load_ttf( $fdir . 'Allison-Regular.ttf' );
        if ( $mont_reg  ) $this->f1_widths = $mont_reg['widths'];
        if ( $allison   ) $this->f4_widths = $allison['widths'];
        $caveat = $allison;  // Handschrift-Flag bleibt kompatibel mit stream_*

        // Objekt-IDs
        $OBJ_CATALOG = 1;
        $OBJ_PAGES   = 2;
        $OBJ_PAGE    = 3;
        $OBJ_CONTENT = 4;
        $next        = 5;

        $OBJ_GS = $next++;   // ExtGState für Hintergrundbild-Transparenz

        // Montserrat Regular (F1)
        $OBJ_F1_FILE = $next++; $OBJ_F1_DESC = $next++; $OBJ_F1 = $next++;
        // Montserrat Bold (F2)
        $OBJ_F2_FILE = $next++; $OBJ_F2_DESC = $next++; $OBJ_F2 = $next++;
        // Allison (F4 – Handschrift)
        $OBJ_F4_FILE = 0; $OBJ_F4_DESC = 0; $OBJ_F4 = 0;
        if ( $allison ) {
            $OBJ_F4_FILE = $next++;
            $OBJ_F4_DESC = $next++;
            $OBJ_F4      = $next++;
        }

        $bg_jpeg = null; $logo_jpeg = null;
        $OBJ_BG = 0; $OBJ_LOGO = 0; $OBJ_LOGO_MASK = 0;

        if ( ! $tpl ) {
            $bg_path = $data['bg_path'] ?? '';
            if ( $bg_path && file_exists( $bg_path ) ) {
                $bg_jpeg = $this->load_image( $bg_path );
                if ( $bg_jpeg ) $OBJ_BG = $next++;
            }
            $logo_path = $data['logo_path'] ?? '';
            if ( $logo_path && file_exists( $logo_path ) ) {
                $logo_jpeg = $this->load_image( $logo_path );
                if ( $logo_jpeg ) {
                    $OBJ_LOGO = $next++;
                    if ( isset( $logo_jpeg['alpha'] ) ) $OBJ_LOGO_MASK = $next++;
                }
            }
        }

        $xobj_map = [];
        if ( $OBJ_BG   ) $xobj_map['Im1'] = $OBJ_BG;
        if ( $OBJ_LOGO ) $xobj_map['Im2'] = $OBJ_LOGO;

        $content = $tpl
            ? $this->stream_template()
            : $this->stream_production( (bool) $OBJ_BG, (bool) $OBJ_LOGO, $logo_jpeg, $caveat );

        $font_res = "/Font << /F1 $OBJ_F1 0 R /F2 $OBJ_F2 0 R";
        if ( $OBJ_F4 ) $font_res .= " /F4 $OBJ_F4 0 R";
        $font_res .= ' >>';

        $xobj_res = '';
        if ( $xobj_map ) {
            $parts = [];
            foreach ( $xobj_map as $n => $id ) $parts[] = "/$n $id 0 R";
            $xobj_res = ' /XObject << ' . implode( ' ', $parts ) . ' >>';
        }

        $gs_res = " /ExtGState << /GS1 $OBJ_GS 0 R >>";

        $this->objs[ $OBJ_CATALOG ] = "<< /Type /Catalog /Pages $OBJ_PAGES 0 R >>";
        $this->objs[ $OBJ_PAGES   ] = "<< /Type /Pages /Kids [$OBJ_PAGE 0 R] /Count 1 >>";
        $this->objs[ $OBJ_PAGE    ] = sprintf(
            "<< /Type /Page /Parent %d 0 R /MediaBox [0 0 %.2f %.2f]\n   /Contents %d 0 R\n   /Resources << %s%s%s >> >>",
            $OBJ_PAGES, $this->w, $this->h, $OBJ_CONTENT, $font_res, $xobj_res, $gs_res
        );
        $this->objs[ $OBJ_CONTENT ] = "<< /Length " . strlen( $content ) . " >>\nstream\n" . $content . "\nendstream";

        $opacity = min( 80, max( 5, (int) ( $data['bg_opacity'] ?? 15 ) ) ) / 100.0;
        $this->objs[ $OBJ_GS ] = "<< /Type /ExtGState /ca " . number_format( $opacity, 2, '.', '' ) . " /CA 1.0 >>";

        // Montserrat Regular (F1) einbetten
        $this->embed_font( $mont_reg, 'Montserrat-Regular', $OBJ_F1_FILE, $OBJ_F1_DESC, $OBJ_F1, false );
        // Montserrat Bold (F2) einbetten
        $this->embed_font( $mont_bold, 'Montserrat-Bold',   $OBJ_F2_FILE, $OBJ_F2_DESC, $OBJ_F2, true  );
        // Allison (F4 – Handschrift) einbetten
        if ( $allison && $OBJ_F4 ) {
            $this->embed_font( $allison, 'Allison-Regular', $OBJ_F4_FILE, $OBJ_F4_DESC, $OBJ_F4, false );
        }

        if ( $bg_jpeg   && $OBJ_BG   ) $this->objs[ $OBJ_BG        ] = $this->image_obj( $bg_jpeg );
        if ( $logo_jpeg && $OBJ_LOGO ) $this->objs[ $OBJ_LOGO      ] = $this->image_obj( $logo_jpeg, $OBJ_LOGO_MASK );
        if ( $logo_jpeg && $OBJ_LOGO_MASK ) $this->objs[ $OBJ_LOGO_MASK ] = $this->alpha_obj( $logo_jpeg );

        return $this->assemble();
    }

    // ── Production-Stream ─────────────────────────────────────────────────────

    private function stream_production( bool $has_bg, bool $has_logo, ?array $logo, ?array $caveat ): string {
        $w  = $this->w;
        $h  = $this->h;
        $p  = $this->p;
        $L  = self::L;
        $ops = [];

        // Spalten-Geometrie
        $split_x     = $w * 0.545;   // Trennlinie x
        $right_x     = $w * 0.565;   // Rechte Spalte ab hier
        $right_w     = $w - $p - $right_x;
        $left_center = $p + ( $split_x - $p ) / 2;

        // ── Hintergrund ──────────────────────────────────────────────────────
        // Immer: cremefarbener Hintergrund
        $ops[] = '0.980 0.973 0.961 rg';
        $ops[] = sprintf( '0 0 %.2f %.2f re f', $w, $h );

        // Hintergrundbild dezent (30 % Deckkraft) darüberlegen
        if ( $has_bg ) {
            $ops[] = sprintf( "q\n/GS1 gs\n%.2f 0 0 %.2f 0 0 cm\n/Im1 Do\nQ", $w, $h );
        }

        // Footer-Balken (sanfter Bogen oben)
        $fh   = $h * $L['footer_h'];
        $wave = 14.0;  // Wellentiefe in Punkten
        // 4 Segmente für glatte Sinuswellen-Annäherung (C1-kontinuierlich an allen Übergängen)
        // k = 0.3647 ist der Bezier-Faktor für eine Viertel-Sinusperiode
        $ops[] = $this->fill( $this->prim );
        $ops[] = sprintf(
            "0 0 m\n%.2f 0 l\n%.2f %.2f l\n" .
            "%.2f %.2f %.2f %.2f %.2f %.2f c\n" .
            "%.2f %.2f %.2f %.2f %.2f %.2f c\n" .
            "%.2f %.2f %.2f %.2f %.2f %.2f c\n" .
            "%.2f %.2f %.2f %.2f 0 %.2f c\nh f",
            $w,
            $w, $fh,
            // Seg 1: (w,fh) → rechter Trog (w*0.75, fh-wave), horizontal ein/aus
            $w*0.909, $fh,         $w*0.841, $fh-$wave,  $w*0.75,  $fh-$wave,
            // Seg 2: (w*0.75, fh-wave) → Mitte (w*0.5, fh), horizontal ein/aus
            $w*0.659, $fh-$wave,   $w*0.591, $fh,        $w*0.5,   $fh,
            // Seg 3: (w*0.5, fh) → linker Trog (w*0.25, fh-wave), horizontal ein/aus
            $w*0.409, $fh,         $w*0.341, $fh-$wave,  $w*0.25,  $fh-$wave,
            // Seg 4: (w*0.25, fh-wave) → (0, fh), horizontal ein/aus
            $w*0.159, $fh-$wave,   $w*0.091, $fh,        $fh
        );

        // Footer Text
        $fs = $this->fs( 0.036 );
        $ft = $this->data['company'] ?? '';
        $fw = $this->tw( $ft, $fs, false );
        $ops[] = $this->tb( $ft, 'F2', $fs, [1,1,1], ( $w - $fw ) / 2, ( $fh - $fs ) / 2 + 1 );

        // Vertikale Trennlinie zwischen den Spalten (volle Höhe)
        $ops[] = $this->fill( [ 0.82, 0.82, 0.82 ] );
        $ops[] = sprintf( '%.2f %.2f 0.5 %.2f re f',
            $split_x,
            $h * $L['footer_h'] + 6,
            $h * ( $L['right_col_top'] - $L['footer_h'] ) - 6
        );

        // ── Logo in rechter Spalte (obere 2/3 der rechten Spalte) ────────────
        $logo_area_bot = $h * $L['box_top'] + 8;
        $logo_area_top = $h * $L['right_col_top'] - 6;

        if ( $has_logo && $logo ) {
            $area_h = $logo_area_top - $logo_area_bot - 16;
            $area_w = $right_w - 28;
            $scale  = min( $area_w / $logo['w'], $area_h / $logo['h'] );
            $lw = $logo['w'] * $scale;
            $lh = $logo['h'] * $scale;
            $lx = $right_x + ( $right_w - $lw ) / 2;
            $ly = $logo_area_bot + 8 + ( $area_h - $lh ) / 2;
            $ops[] = sprintf( "q\n%.4f 0 0 %.4f %.4f %.4f cm\n/Im2 Do\nQ", $lw, $lh, $lx, $ly );
        }

        // ── GUTSCHEIN Titel ───────────────────────────────────────────────────
        $ts = $this->fs( 0.090 );
        $tt = 'GUTSCHEIN';
        $tw = $this->tw( $tt, $ts, false );
        $tx = $p + ( $split_x - $p - $tw ) / 2;
        $ops[] = $this->tb( $tt, 'F2', $ts, $this->prim, $tx, $h * $L['title_y'] );

        // ── Linke Spalte ──────────────────────────────────────────────────────
        $ls = $this->fs( 0.027 );

        // FÜR / Empfänger
        $ops[] = $this->lbl( 'FÜR', $ls, $p, $h * $L['for_label'] );
        $rs = $this->fs( 0.085 );
        $recipient = $this->trunc( $this->data['recipient'] ?? '', 22 );
        $rec_w = $this->tw( $recipient, $rs, (bool) $caveat );
        $rec_x = $left_center - $rec_w / 2;
        if ( $caveat ) {
            $ops[] = $this->tb_caveat( $recipient, $rs, [ 0.12, 0.12, 0.12 ], $rec_x, $h * $L['recipient_y'] );
        } else {
            $ops[] = $this->tb( $recipient, 'F2', $rs, [ 0.12, 0.12, 0.12 ], $rec_x, $h * $L['recipient_y'] );
        }

        // BETRAG
        $as = $this->fs( 0.128 );
        $ops[] = $this->lbl( 'BETRAG', $ls, $p, $h * $L['amount_label'] );
        $amt_txt = $this->data['amount'] ?? '';
        $amt_x   = $left_center - $this->tw( $amt_txt, $as ) / 2;
        $ops[] = $this->tb( $amt_txt, 'F2', $as, $this->prim, $amt_x, $h * $L['amount_y'] );

        // NACHRICHT
        $msg = trim( $this->data['message'] ?? '' );
        if ( $msg ) {
            $max_w   = $split_x - $p - 8;
            $max_h   = ( $L['msg_y'] - $L['footer_h'] - 0.04 ) * $h; // verfügbare Höhe
            $ms      = $this->fs( 0.065 );
            // Schriftgröße verkleinern bis alle Zeilen in den verfügbaren Bereich passen
            while ( $ms > $this->fs( 0.030 ) ) {
                $lead  = $ms * 1.45;
                $lines = $this->wrap( $msg, $ms, $max_w, (bool) $caveat );
                if ( count( $lines ) * $lead <= $max_h ) break;
                $ms -= 0.5;
            }
            $lead  = $ms * 1.45;
            $lines = $this->wrap( $msg, $ms, $max_w, (bool) $caveat );
            $ops[] = $this->lbl( 'NACHRICHT', $ls, $p, $h * $L['msg_label'] );
            if ( $caveat ) {
                $ops[] = $this->ml_centered( $lines, 'F4', $ms, [ 0.28, 0.28, 0.28 ], $left_center, $h * $L['msg_y'], $lead, true );
            } else {
                $ops[] = $this->ml_centered( $lines, 'F1', $ms, [ 0.28, 0.28, 0.28 ], $left_center, $h * $L['msg_y'], $lead, false );
            }
        }

        // ── Rechte Spalte: Code-Box ───────────────────────────────────────────
        $box_y = $h * $L['box_bot'];
        $box_h = $h * $L['box_top'] - $box_y;
        [ $pr, $pg, $pb ] = $this->prim;

        // Box-Hintergrund
        $ops[] = sprintf( '%.3f %.3f %.3f rg',
            0.88 + $pr * 0.12, 0.92 + $pg * 0.08, 0.89 + $pb * 0.11 );
        $ops[] = sprintf( '%.2f %.2f %.2f %.2f re f', $right_x, $box_y, $right_w, $box_h );

        // Box-Rahmen
        $ops[] = $this->fill( $this->prim, true );
        $ops[] = '0.8 w';
        $ops[] = sprintf( '%.2f %.2f %.2f %.2f re S', $right_x, $box_y, $right_w, $box_h );

        // Code-Label
        $cl_s = $this->fs( 0.024 );
        $ops[] = $this->lbl( 'GUTSCHEINCODE', $cl_s, $right_x + 10, $h * $L['code_label'] );

        // Code zentriert (kleinere Schrift für kompaktere Box)
        $code   = $this->data['code'] ?? '';
        $cs     = $this->fs( 0.050 );
        $code_w = $this->tw( $code, $cs, false );
        $ops[]  = $this->tb( $code, 'F2', $cs, [ 0.08, 0.08, 0.08 ], $right_x + ( $right_w - $code_w ) / 2, $h * $L['code_y'] );

        // Gültig bis zentriert
        $vt  = 'Gültig bis: ' . ( $this->data['validity'] ?? '' );
        $vw  = $this->tw( $vt, $cl_s, false );
        $ops[] = $this->tb( $vt, 'F1', $cl_s, [ 0.45, 0.45, 0.45 ], $right_x + ( $right_w - $vw ) / 2, $h * $L['validity_y'] );

        return implode( "\n", array_filter( $ops ) );
    }

    // ── Template-Stream ───────────────────────────────────────────────────────

    private function stream_template(): string {
        $w  = $this->w; $h = $this->h; $p = $this->p; $L = self::L; $ops = [];
        $split_x = $w * 0.545; $right_x = $w * 0.565; $right_w = $w - $p - $right_x;

        $ops[] = '0.980 0.973 0.961 rg';
        $ops[] = sprintf( '0 0 %.2f %.2f re f', $w, $h );
        $ops[] = $this->fill( $this->prim, true );
        $ops[] = '1.5 w';
        $ops[] = sprintf( '1 1 %.2f %.2f re S', $w - 2, $h - 2 );

        $fh   = $h * $L['footer_h'];
        $wave = 14.0;
        $ops[] = $this->fill( $this->prim );
        $ops[] = sprintf(
            "0 0 m\n%.2f 0 l\n%.2f %.2f l\n" .
            "%.2f %.2f %.2f %.2f %.2f %.2f c\n" .
            "%.2f %.2f %.2f %.2f %.2f %.2f c\n" .
            "%.2f %.2f %.2f %.2f %.2f %.2f c\n" .
            "%.2f %.2f %.2f %.2f 0 %.2f c\nh f",
            $w,
            $w, $fh,
            $w*0.909, $fh,         $w*0.841, $fh-$wave,  $w*0.75,  $fh-$wave,
            $w*0.659, $fh-$wave,   $w*0.591, $fh,        $w*0.5,   $fh,
            $w*0.409, $fh,         $w*0.341, $fh-$wave,  $w*0.25,  $fh-$wave,
            $w*0.159, $fh-$wave,   $w*0.091, $fh,        $fh
        );
        $ft = 'FOOTER'; $fs = $this->fs( 0.036 );
        $ops[] = $this->tb( $ft, 'F1', $fs, [1,1,1], ($w - $this->tw($ft,$fs,false))/2, ($fh-$fs)/2+1 );

        $ts = $this->fs(0.090); $tt = 'GUTSCHEIN';
        $tw = $this->tw($tt,$ts,false);
        $ops[] = $this->tb($tt,'F2',$ts,$this->prim,$p+($split_x-$p-$tw)/2,$h*$L['title_y']);

        $ls = $this->fs(0.027);
        $ops[] = $this->lbl('FÜR',$ls,$p,$h*$L['for_label']);
        $ops[] = $this->tb('Empfänger Name','F1',$this->fs(0.085),[0.72,0.72,0.72],$p,$h*$L['recipient_y']);
        $ops[] = $this->lbl('BETRAG',$ls,$p,$h*$L['amount_label']);
        $ops[] = $this->tb('50,00 €','F2',$this->fs(0.128),$this->prim,$p,$h*$L['amount_y']);
        $ops[] = $this->lbl('NACHRICHT',$ls,$p,$h*$L['msg_label']);
        $ops[] = $this->tb('Persönliche Nachricht…','F1',$this->fs(0.065),[0.72,0.72,0.72],$p,$h*$L['msg_y']);

        // Logo-Bereich (rechte Spalte, obere 2/3)
        $logo_area_bot = $h * $L['box_top'] + 8;
        $logo_area_h   = $h * $L['right_col_top'] - 6 - $logo_area_bot;
        $ops[] = $this->drect($right_x, $logo_area_bot, $right_w, $logo_area_h);
        $lt = 'LOGO'; $ls2 = $this->fs(0.026);
        $ops[] = $this->tb($lt,'F1',$ls2,[0.6,0.6,0.6],$right_x+15,$logo_area_bot+$logo_area_h/2-$ls2/2);

        // Code-Box (rechte Spalte, unteres 1/3)
        $box_y = $h*$L['box_bot']; $box_h = $h*$L['box_top'] - $box_y;
        $ops[] = $this->drect($right_x,$box_y,$right_w,$box_h);
        $cl_s = $this->fs(0.024);
        $code = 'XXXX-XXXX-XXXX-XXXX'; $cs = $this->fs(0.050);
        $ops[] = $this->lbl('GUTSCHEINCODE',$cl_s,$right_x+10,$h*$L['code_label']);
        $ops[] = $this->tb($code,'F2',$cs,[0.72,0.72,0.72],$right_x+($right_w-$this->tw($code,$cs,false))/2,$h*$L['code_y']);
        $vt='Gültig bis: TT.MM.JJJJ'; $vw=$this->tw($vt,$cl_s,false);
        $ops[] = $this->tb($vt,'F1',$cl_s,[0.6,0.6,0.6],$right_x+($right_w-$vw)/2,$h*$L['validity_y']);

        return implode("\n", array_filter($ops));
    }

    // ── Font einbetten (TrueType) ─────────────────────────────────────────────

    private function embed_font( ?array $ttf, string $name, int $obj_file, int $obj_desc, int $obj_font, bool $bold ): void {
        if ( ! $ttf ) {
            // Fallback auf eingebaute Type1-Fonts wenn TTF nicht geladen
            $base = $bold ? '/Helvetica-Bold' : '/Helvetica';
            $this->objs[ $obj_font ] = "<< /Type /Font /Subtype /Type1 /BaseFont $base /Encoding /WinAnsiEncoding >>";
            return;
        }
        $widths_str = implode( ' ', $ttf['widths'] );
        $flags      = $bold ? ( 32 | 262144 ) : 32;
        $stem       = $bold ? 140 : 80;
        // WICHTIG: Kein sprintf() – Binary-Daten enthalten Null-Bytes
        $this->objs[ $obj_file ] =
            "<< /Length " . strlen( $ttf['data'] ) . " /Length1 " . strlen( $ttf['data'] ) . " >>\n" .
            "stream\n" . $ttf['data'] . "\nendstream";
        $this->objs[ $obj_desc ] =
            "<< /Type /FontDescriptor /FontName /$name\n" .
            "   /Flags $flags\n" .
            "   /FontBBox [" . $ttf['x_min'] . " " . $ttf['y_min'] . " " . $ttf['x_max'] . " " . $ttf['y_max'] . "]\n" .
            "   /ItalicAngle " . $ttf['italic_angle'] . "\n" .
            "   /Ascent " . $ttf['ascent'] . " /Descent " . $ttf['descent'] . "\n" .
            "   /CapHeight " . $ttf['cap_height'] . " /StemV $stem\n" .
            "   /FontFile2 $obj_file 0 R >>";
        $this->objs[ $obj_font ] =
            "<< /Type /Font /Subtype /TrueType /BaseFont /$name\n" .
            "   /FirstChar 32 /LastChar 255\n" .
            "   /Widths [$widths_str]\n" .
            "   /FontDescriptor $obj_desc 0 R\n" .
            "   /Encoding /WinAnsiEncoding >>";
    }

    // ── TTF laden ─────────────────────────────────────────────────────────────

    private function load_ttf( string $path ): ?array {
        $data = @file_get_contents( $path );
        if ( ! $data || strlen( $data ) < 16 ) return null;

        $num_tables = unpack( 'n', substr( $data, 4, 2 ) )[1];
        $tables = [];
        for ( $i = 0; $i < $num_tables; $i++ ) {
            $off = 12 + $i * 16;
            $tag = substr( $data, $off, 4 );
            $tables[$tag] = [
                'offset' => unpack( 'N', substr( $data, $off + 8,  4 ) )[1],
                'length' => unpack( 'N', substr( $data, $off + 12, 4 ) )[1],
            ];
        }

        if ( ! isset( $tables['head'], $tables['hhea'], $tables['hmtx'], $tables['maxp'], $tables['cmap'] ) ) {
            return null;
        }

        // head
        $ho    = $tables['head']['offset'];
        $units = unpack( 'n', substr( $data, $ho + 18, 2 ) )[1];
        $x_min = $this->s16( unpack( 'n', substr( $data, $ho + 36, 2 ) )[1] );
        $y_min = $this->s16( unpack( 'n', substr( $data, $ho + 38, 2 ) )[1] );
        $x_max = $this->s16( unpack( 'n', substr( $data, $ho + 40, 2 ) )[1] );
        $y_max = $this->s16( unpack( 'n', substr( $data, $ho + 42, 2 ) )[1] );

        // hhea
        $hho     = $tables['hhea']['offset'];
        $ascent  = $this->s16( unpack( 'n', substr( $data, $hho + 4,  2 ) )[1] );
        $descent = $this->s16( unpack( 'n', substr( $data, $hho + 6,  2 ) )[1] );
        $n_hmet  = unpack( 'n', substr( $data, $hho + 34, 2 ) )[1];

        // maxp
        $n_glyphs = unpack( 'n', substr( $data, $tables['maxp']['offset'] + 4, 2 ) )[1];

        // hmtx
        $hmo = $tables['hmtx']['offset'];
        $aw  = [];
        for ( $i = 0; $i < $n_hmet; $i++ ) {
            $aw[$i] = unpack( 'n', substr( $data, $hmo + $i * 4, 2 ) )[1];
        }
        $last = end( $aw );
        for ( $i = $n_hmet; $i < $n_glyphs; $i++ ) $aw[$i] = $last;

        // cmap – Format 4
        $co       = $tables['cmap']['offset'];
        $n_subs   = unpack( 'n', substr( $data, $co + 2, 2 ) )[1];
        $fmt4_off = 0;
        for ( $i = 0; $i < $n_subs; $i++ ) {
            $so   = $co + 4 + $i * 8;
            $plat = unpack( 'n', substr( $data, $so,     2 ) )[1];
            $enc  = unpack( 'n', substr( $data, $so + 2, 2 ) )[1];
            $soff = unpack( 'N', substr( $data, $so + 4, 4 ) )[1];
            if ( ( $plat === 3 && $enc === 1 ) || $plat === 0 ) {
                if ( unpack( 'n', substr( $data, $co + $soff, 2 ) )[1] === 4 ) {
                    $fmt4_off = $co + $soff;
                    break;
                }
            }
        }

        $c2g = [];
        if ( $fmt4_off ) {
            $seg_count = unpack( 'n', substr( $data, $fmt4_off + 6, 2 ) )[1] / 2;
            $end_off   = $fmt4_off + 14;
            $start_off = $end_off   + 2 + $seg_count * 2;
            $delta_off = $start_off + $seg_count * 2;
            $range_off = $delta_off + $seg_count * 2;

            for ( $i = 0; $i < $seg_count; $i++ ) {
                $end_c   = unpack( 'n', substr( $data, $end_off   + $i * 2, 2 ) )[1];
                $start_c = unpack( 'n', substr( $data, $start_off + $i * 2, 2 ) )[1];
                $delta   = $this->s16( unpack( 'n', substr( $data, $delta_off + $i * 2, 2 ) )[1] );
                $range   = unpack( 'n', substr( $data, $range_off + $i * 2, 2 ) )[1];
                if ( $start_c === 0xFFFF ) break;
                for ( $c = $start_c; $c <= $end_c; $c++ ) {
                    if ( $range === 0 ) {
                        $c2g[$c] = ( $c + $delta ) & 0xFFFF;
                    } else {
                        $go  = $range_off + $i * 2 + $range + ( $c - $start_c ) * 2;
                        $gid = unpack( 'n', substr( $data, $go, 2 ) )[1];
                        $c2g[$c] = $gid ? ( ( $gid + $delta ) & 0xFFFF ) : 0;
                    }
                }
            }
        }

        // Widths-Array WinAnsi (Zeichen 32–255)
        $scale  = 1000.0 / $units;
        $widths = [];
        for ( $c = 32; $c <= 255; $c++ ) {
            $uni    = $this->winansi_to_unicode( $c );
            $gid    = $c2g[$uni] ?? 0;
            $widths[] = isset( $aw[$gid] ) ? (int) round( $aw[$gid] * $scale ) : 500;
        }

        $italic = 0;
        if ( isset( $tables['post'] ) ) {
            $po  = $tables['post']['offset'];
            $int = $this->s16( unpack( 'n', substr( $data, $po + 4, 2 ) )[1] );
            $fra = unpack( 'n', substr( $data, $po + 6, 2 ) )[1];
            $italic = $int + $fra / 65536.0;
        }

        $sm = 1000.0 / $units;
        return [
            'data'         => $data,
            'ascent'       => (int) round( $ascent  * $sm ),
            'descent'      => (int) round( $descent * $sm ),
            'cap_height'   => (int) round( $ascent  * $sm * 0.72 ),
            'x_min'        => (int) round( $x_min * $sm ),
            'y_min'        => (int) round( $y_min * $sm ),
            'x_max'        => (int) round( $x_max * $sm ),
            'y_max'        => (int) round( $y_max * $sm ),
            'italic_angle' => (int) $italic,
            'widths'       => $widths,
        ];
    }

    private function s16( int $v ): int { return $v > 32767 ? $v - 65536 : $v; }

    private function winansi_to_unicode( int $c ): int {
        static $map = [
            0x80=>0x20AC,0x82=>0x201A,0x83=>0x0192,0x84=>0x201E,0x85=>0x2026,
            0x86=>0x2020,0x87=>0x2021,0x88=>0x02C6,0x89=>0x2030,0x8A=>0x0160,
            0x8B=>0x2039,0x8C=>0x0152,0x8E=>0x017D,0x91=>0x2018,0x92=>0x2019,
            0x93=>0x201C,0x94=>0x201D,0x95=>0x2022,0x96=>0x2013,0x97=>0x2014,
            0x98=>0x02DC,0x99=>0x2122,0x9A=>0x0161,0x9B=>0x203A,0x9C=>0x0153,
            0x9E=>0x017E,0x9F=>0x0178,
        ];
        return $map[$c] ?? $c;
    }

    // ── Bilder ────────────────────────────────────────────────────────────────

    private function load_image( string $path ): ?array {
        $info = @getimagesize( $path );
        if ( ! $info ) return null;
        [ $iw, $ih ] = $info;
        if ( $info['mime'] === 'image/jpeg' ) {
            $d = file_get_contents( $path );
            return $d ? [ 'data' => $d, 'w' => $iw, 'h' => $ih ] : null;
        }
        if ( $info['mime'] === 'image/png' && function_exists( 'imagecreatefrompng' ) ) {
            $src = @imagecreatefrompng( $path );
            if ( ! $src ) return null;
            // Preserve alpha channel
            $dst = imagecreatetruecolor( $iw, $ih );
            imagealphablending( $dst, false );
            imagesavealpha( $dst, true );
            imagecopy( $dst, $src, 0, 0, 0, 0, $iw, $ih );
            imagedestroy( $src );
            // Extract alpha channel: GD uses 0=opaque,127=transparent → PDF: 255=opaque,0=transparent
            $alpha = '';
            for ( $y = 0; $y < $ih; $y++ ) {
                for ( $x = 0; $x < $iw; $x++ ) {
                    $gd_a  = ( imagecolorat( $dst, $x, $y ) >> 24 ) & 0x7F;
                    $alpha .= chr( (int) round( ( 127 - $gd_a ) * 255 / 127 ) );
                }
            }
            // Convert to JPEG for RGB data
            imagealphablending( $dst, true );
            ob_start(); imagejpeg( $dst, null, 92 ); $jpeg = ob_get_clean(); imagedestroy( $dst );
            if ( ! $jpeg || strlen( $jpeg ) <= 100 ) return null;
            return [ 'data' => $jpeg, 'alpha' => $alpha, 'w' => $iw, 'h' => $ih ];
        }
        return null;
    }

    private function image_obj( array $img, int $smask_id = 0 ): string {
        $smask = $smask_id ? "\n   /SMask $smask_id 0 R" : '';
        return
            "<< /Type /XObject /Subtype /Image /Width " . $img['w'] . " /Height " . $img['h'] . "\n" .
            "   /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length " . strlen( $img['data'] ) . $smask . " >>\n" .
            "stream\n" . $img['data'] . "\nendstream";
    }

    private function alpha_obj( array $img ): string {
        // Raw 8-bit grayscale alpha channel as PDF SMask image (no compression)
        return
            "<< /Type /XObject /Subtype /Image /Width " . $img['w'] . " /Height " . $img['h'] . "\n" .
            "   /ColorSpace /DeviceGray /BitsPerComponent 8 /Length " . strlen( $img['alpha'] ) . " >>\n" .
            "stream\n" . $img['alpha'] . "\nendstream";
    }

    // ── PDF assemblieren ──────────────────────────────────────────────────────

    private function assemble(): string {
        ksort( $this->objs );
        $max = max( array_keys( $this->objs ) );
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        foreach ( $this->objs as $n => $body ) {
            $this->offsets[$n] = strlen( $pdf );
            $pdf .= "$n 0 obj\n$body\nendobj\n";
        }
        $xref = strlen( $pdf );
        $size = $max + 1;
        $pdf .= "xref\n0 $size\n0000000000 65535 f \n";
        for ( $n = 1; $n < $size; $n++ ) {
            $pdf .= isset( $this->offsets[$n] )
                ? sprintf( "%010d 00000 n \n", $this->offsets[$n] )
                : "0000000000 65535 f \n";
        }
        $pdf .= "trailer\n<< /Size $size /Root 1 0 R >>\nstartxref\n$xref\n%%EOF";
        return $pdf;
    }

    // ── Zeichen-Hilfen ────────────────────────────────────────────────────────

    private function fill( array $c, bool $stroke = false ): string {
        return sprintf( '%.4f %.4f %.4f %s', $c[0], $c[1], $c[2], $stroke ? 'RG' : 'rg' );
    }

    private function tb( string $txt, string $font, float $size, array $col, float $x, float $y ): string {
        return "BT\n/$font " . number_format( $size, 2, '.', '' ) . " Tf\n" .
               $this->fill( $col ) . "\n" .
               sprintf( '1 0 0 1 %.2f %.2f Tm', $x, $y ) . "\n" .
               $this->str( $txt ) . " Tj\nET";
    }

    private function tb_caveat( string $txt, float $size, array $col, float $x, float $y ): string {
        return "BT\n/F4 " . number_format( $size, 2, '.', '' ) . " Tf\n" .
               $this->fill( $col ) . "\n" .
               sprintf( '1 0 0 1 %.2f %.2f Tm', $x, $y ) . "\n" .
               $this->str( $txt ) . " Tj\nET";
    }

    private function ml( array $lines, string $font, float $size, array $col, float $x, float $y, float $lead ): string {
        $parts = [ "BT", "/$font " . number_format($size,2,'.',''). " Tf", $this->fill($col),
            sprintf('%.2f TL', $lead), sprintf('1 0 0 1 %.2f %.2f Tm', $x, $y) ];
        foreach ( $lines as $l ) $parts[] = $this->str($l) . ' Tj T*';
        $parts[] = 'ET';
        return implode("\n", $parts);
    }

    private function ml_caveat( array $lines, float $size, array $col, float $x, float $y, float $lead ): string {
        $parts = [ "BT", "/F4 " . number_format($size,2,'.',''). " Tf", $this->fill($col),
            sprintf('%.2f TL', $lead), sprintf('1 0 0 1 %.2f %.2f Tm', $x, $y) ];
        foreach ( $lines as $l ) $parts[] = $this->str($l) . ' Tj T*';
        $parts[] = 'ET';
        return implode("\n", $parts);
    }

    private function ml_centered( array $lines, string $font, float $size, array $col, float $center_x, float $y, float $lead, bool $caveat = false ): string {
        $parts = [];
        foreach ( $lines as $i => $line ) {
            $lw = $this->tw( $line, $size, $caveat );
            $x  = $center_x - $lw / 2;
            $ly = $y - $i * $lead;
            $parts[] = "BT\n/$font " . number_format( $size, 2, '.', '' ) . " Tf\n" .
                       $this->fill( $col ) . "\n" .
                       sprintf( '1 0 0 1 %.2f %.2f Tm', $x, $ly ) . "\n" .
                       $this->str( $line ) . " Tj\nET";
        }
        return implode( "\n", $parts );
    }

    private function lbl( string $t, float $s, float $x, float $y ): string {
        return $this->tb( $t, 'F1', $s, [ 0.52, 0.52, 0.52 ], $x, $y );
    }

    private function drect( float $x, float $y, float $rw, float $rh ): string {
        return "q\n" . $this->fill([0.55,0.55,0.55],true) . "\n0.7 w\n[4 3] 0 d\n" .
               sprintf('%.2f %.2f %.2f %.2f re S', $x, $y, $rw, $rh) . "\n[] 0 d\nQ";
    }

    /** UTF-8 → WinAnsi (ISO-8859-1 + € als \200) */
    private function str( string $text ): string {
        // 1. Geschütztes Leerzeichen (U+00A0, UTF-8: \xC2\xA0) → normales Leerzeichen
        //    wc_price() gibt "20,00&nbsp;€" zurück; nach html_entity_decode bleibt \xC2\xA0
        //    Das \xC2-Byte würde sonst als "Â" im PDF auftauchen.
        $text = str_replace( "\xC2\xA0", ' ', $text );

        // 2. € (U+20AC) durch Platzhalter \x01 ersetzen – BEVOR iconv läuft,
        //    damit iconv gültiges UTF-8 erhält (kein \x80-Byte).
        //    Nach iconv wird \x01 → \x80 (WinAnsi-Position für €).
        $text = str_replace( '€', "\x01", $text );

        $s = function_exists( 'iconv' )
            ? ( iconv( 'UTF-8', 'ISO-8859-1//TRANSLIT', $text ) ?: $text )
            : mb_convert_encoding( $text, 'ISO-8859-1', 'UTF-8' );

        // 3. Platzhalter → WinAnsi-€-Byte
        $s = str_replace( "\x01", "\x80", $s );

        $out = '(';
        for ( $i = 0, $l = strlen( $s ); $i < $l; $i++ ) {
            $c = ord( $s[$i] );
            if ( $c === 40 || $c === 41 || $c === 92 ) $out .= '\\' . chr($c);
            else $out .= '\\' . sprintf('%03o', $c);
        }
        return $out . ')';
    }

    private function fs( float $r ): float { return round( $this->h * $r, 1 ); }

    private function tw( string $t, float $s, bool $caveat = false ): float {
        if ( $caveat ) {
            // Allison: echte TTF-Breiten verwenden wenn verfügbar
            if ( ! empty( $this->f4_widths ) ) {
                $enc = str_replace( "\xC2\xA0", ' ', $t );
                $enc = str_replace( '€', "\x01", $enc );
                $enc = function_exists( 'iconv' )
                    ? ( iconv( 'UTF-8', 'ISO-8859-1//TRANSLIT', $enc ) ?: $enc )
                    : mb_convert_encoding( $enc, 'ISO-8859-1', 'UTF-8' );
                $enc = str_replace( "\x01", "\x80", $enc );
                $total = 0;
                for ( $i = 0, $l = strlen( $enc ); $i < $l; $i++ ) {
                    $byte = ord( $enc[$i] );
                    if ( $byte >= 32 && $byte <= 255 ) {
                        $total += $this->f4_widths[ $byte - 32 ] ?? 500;
                    }
                }
                return $total * $s / 1000.0;
            }
            // Fallback (template mode – no TTF loaded)
            $narrow = ['f','i','j','l','r','t','1','!','|','.',',',';',':','/'];
            $wide   = ['m','w'];
            $total  = 0.0;
            foreach ( preg_split('//u', $t, -1, PREG_SPLIT_NO_EMPTY) as $ch ) {
                $total += in_array($ch,$narrow,true) ? 0.40 : ( in_array($ch,$wide,true) ? 0.74 : 0.62 );
            }
            return $total * $s;
        }
        // Montserrat: echte TTF-Breiten verwenden wenn verfügbar
        if ( ! empty( $this->f1_widths ) ) {
            $enc = str_replace( "\xC2\xA0", ' ', $t );
            $enc = str_replace( '€', "\x01", $enc );
            $enc = function_exists( 'iconv' )
                ? ( iconv( 'UTF-8', 'ISO-8859-1//TRANSLIT', $enc ) ?: $enc )
                : mb_convert_encoding( $enc, 'ISO-8859-1', 'UTF-8' );
            $enc   = str_replace( "\x01", "\x80", $enc );
            $total = 0;
            for ( $i = 0, $l = strlen( $enc ); $i < $l; $i++ ) {
                $byte = ord( $enc[$i] );
                if ( $byte >= 32 && $byte <= 255 ) {
                    $total += $this->f1_widths[ $byte - 32 ] ?? 500;
                }
            }
            return $total * $s / 1000.0;
        }
        // Fallback-Schätzung (Helvetica-Proportionen)
        $narrow  = ['f','i','j','l','r','t','!','|','.',',',';',':','/','-',' ','I','J'];
        $wide    = ['m','w','W','M','G','O','Q','C','D','H','N','U'];
        $upper   = ['A','B','E','F','K','L','P','R','S','T','V','X','Y','Z'];
        $total   = 0.0;
        foreach ( preg_split('//u', $t, -1, PREG_SPLIT_NO_EMPTY) as $ch ) {
            if ( in_array($ch, $narrow, true) )      $total += 0.34;
            elseif ( in_array($ch, $wide, true) )    $total += 0.72;
            elseif ( in_array($ch, $upper, true ) )  $total += 0.65;
            elseif ( ctype_digit($ch) )              $total += 0.60;
            else                                     $total += 0.54;
        }
        return $total * $s;
    }

    private function wrap( string $text, float $size, float $max_w, bool $caveat = false ): array {
        $words = explode(' ', $text); $lines = []; $line = '';
        foreach ( $words as $word ) {
            $test = $line === '' ? $word : "$line $word";
            if ( $this->tw($test,$size,$caveat) <= $max_w ) { $line = $test; }
            else { if ($line !== '') $lines[] = $line; $line = $word; }
        }
        if ($line !== '') $lines[] = $line;
        return array_slice($lines, 0, 4);
    }

    private function trunc( string $t, int $max ): string {
        return mb_strlen($t) > $max ? mb_substr($t,0,$max-1) . '…' : $t;
    }

    private static function hex2rgb( string $hex ): array {
        $hex = ltrim($hex,'#');
        if (strlen($hex)===3) $hex=$hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
        return [hexdec(substr($hex,0,2))/255, hexdec(substr($hex,2,2))/255, hexdec(substr($hex,4,2))/255];
    }
}
