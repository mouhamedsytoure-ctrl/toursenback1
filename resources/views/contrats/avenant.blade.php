<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<style>
  @page { margin: 90px 45px 60px 45px; }
  body { font-family: "DejaVu Serif", serif; font-size: 12px; color:#000; line-height:1.5; text-align:justify; }
  .logo { text-align:center; margin-bottom:6px; }
  .logo img { width:300px; }
  .entete { text-align:center; font-weight:bold; }
  h2.titre { text-align:center; text-decoration:underline; font-size:14px; margin:14px 0; }
  h3 { text-decoration:underline; font-size:12.5px; margin:14px 0 4px; }
  p { margin:6px 0; }
  .sign { margin-top:50px; width:100%; }
  .sign td { width:50%; vertical-align:top; }
  .b { font-weight:bold; }
  .sign img { height:55px; margin:6px 0; }
</style>
</head>
<body>
  @include("contrats._projet")
  <div class="logo"><img src="{{ $logo }}" alt="SITS SUARL"></div>
  <div class="entete">
    Rue 13x12 Médina, Dakar, Sénégal, Tel : 3388227328 / 775660377 e-mail :<br>
    sitssuarl@gmail.com
  </div>
  <h2 class="titre">AVENANT N°{{ $numero }} AU CONTRAT DE LOCATION N°{{ $contratId }}</h2>

  <p><span class="b">Entre les soussignés :</span></p>
  <p><span class="b">SITS SUARL</span> représenté par <span class="b">Daouda Sikhou TIMERA</span>, ci-après dénommé, le bailleur,</p>
  <p><span class="b">D'une part,</span></p>
  <p><span class="b">ET</span></p>
  <p>{{ $civ }} <span class="b">{{ $nom }}</span>@if(!empty($identite)), {{ $identite }}@endif, ci-après dénommé le preneur,</p>
  <p><span class="b">D'autre part,</span></p>

  <h3>PRÉAMBULE</h3>
  <p>Les parties sont liées par le contrat de location n°{{ $contratId }} ayant pris effet le <span class="b">{{ $contratDebut }}</span>,
     portant sur un {{ $logementTxt }}. Elles ont convenu de le modifier dans les conditions ci-après.</p>

  <h3>ARTICLE 1 — DURÉE</h3>
  <p>Le bail est prolongé. Sa date de fin, initialement fixée au <span class="b">{{ $ancienneFin }}</span>,
     est portée au <span class="b">{{ $nouvelleFin }}</span>.</p>

  @php $n = 2; @endphp
  @if($loyerChange)
    <h3>ARTICLE {{ $n++ }} — LOYER</h3>
    <p>À compter de la prise d'effet du présent avenant, le loyer mensuel passe de {{ number_format($ancienLoyer, 0, ',', ' ') }} FCFA
       à <span class="b">{{ $nouveauLoyerLettres }} francs ({{ number_format($nouveauLoyer, 0, ',', ' ') }} FCFA)</span>.</p>
  @endif
  @if($cautionChange)
    <h3>ARTICLE {{ $n++ }} — GARANTIE</h3>
    <p>Le montant de la caution passe de {{ number_format($ancienneCaution, 0, ',', ' ') }} FCFA
       à <span class="b">{{ $nouvelleCautionLettres }} francs ({{ number_format($nouvelleCaution, 0, ',', ' ') }} FCFA)</span>.</p>
  @endif

  <h3>ARTICLE {{ $n }} — AUTRES CLAUSES</h3>
  <p>Toutes les autres clauses et conditions du contrat de location demeurent inchangées et continuent de produire leurs effets.</p>

  <p>Fait à <span class="b">{{ strtoupper($villeImm) }}</span> le <span class="b">{{ $dateAvenant }}</span>, en deux exemplaires.</p>

  <table class="sign">
    <tr>
      <td style="text-align:center;">
        <span class="b">LE BAILLEUR</span><br>SITS SUARL<br>Daouda Sikhou TIMERA<br>
        @if(!empty($signatureBailleur))
          <img src="{{ $signatureBailleur }}" alt="Signature du bailleur">
        @else
          <br><br>
        @endif
      </td>
      <td style="text-align:center;">
        <span class="b">LE PRENEUR</span><br><i>Précédé de la mention "lu et approuvé"</i><br>{{ $nom }}<br>
        @if(!empty($signaturePreneur))
          <img src="{{ $signaturePreneur }}" alt="Signature du preneur">
        @else
          <br><br>
        @endif
      </td>
    </tr>
  </table>
  @include("contrats._certificat")
</body>
</html>
