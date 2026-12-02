@if(!empty($certificat))
  <div style="page-break-before: always;"></div>
  <h2 class="titre">CERTIFICAT DE SIGNATURE ÉLECTRONIQUE</h2>
  <p>Le présent certificat fait partie intégrante du document <span class="b">{{ $certificat['reference'] }}</span>.
     Il récapitule les éléments recueillis lors de chaque signature (loi n° 2008-08 du 25 janvier 2008
     sur les transactions électroniques).</p>

  @foreach($certificat['signataires'] as $s)
    <table style="width:100%; border-collapse:collapse; margin:12px 0; font-size:11px;">
      <tr><td colspan="2" style="background:#eee; padding:5px 8px; font-weight:bold;">{{ $s['role'] }} — {{ $s['nom'] }}</td></tr>
      <tr><td style="width:32%; padding:4px 8px; border-bottom:1px solid #ddd;">Date et heure</td><td style="padding:4px 8px; border-bottom:1px solid #ddd;">{{ $s['date'] }}</td></tr>
      <tr><td style="padding:4px 8px; border-bottom:1px solid #ddd;">Méthode</td><td style="padding:4px 8px; border-bottom:1px solid #ddd;">{{ $s['methode'] }}</td></tr>
      @if($s['code'])<tr><td style="padding:4px 8px; border-bottom:1px solid #ddd;">Vérification d'identité</td><td style="padding:4px 8px; border-bottom:1px solid #ddd;">{{ $s['code'] }}</td></tr>@endif
      @if($s['consentement'])<tr><td style="padding:4px 8px; border-bottom:1px solid #ddd;">Consentement</td><td style="padding:4px 8px; border-bottom:1px solid #ddd;">{{ $s['consentement'] }}</td></tr>@endif
      @if($s['compte'])<tr><td style="padding:4px 8px; border-bottom:1px solid #ddd;">Compte utilisé</td><td style="padding:4px 8px; border-bottom:1px solid #ddd;">{{ $s['compte'] }}</td></tr>@endif
      @if($s['ip'])<tr><td style="padding:4px 8px; border-bottom:1px solid #ddd;">Adresse IP</td><td style="padding:4px 8px; border-bottom:1px solid #ddd;">{{ $s['ip'] }}</td></tr>@endif
      @if($s['appareil'])<tr><td style="padding:4px 8px; border-bottom:1px solid #ddd;">Appareil</td><td style="padding:4px 8px; border-bottom:1px solid #ddd; font-size:9.5px;">{{ $s['appareil'] }}</td></tr>@endif
    </table>
  @endforeach

  <p style="font-size:11px;">Document figé le <span class="b">{{ $certificat['fige_le'] }}</span>, au moment de la dernière signature.
     Il est conservé à l'identique dans le système de SITS SUARL et ne peut plus être modifié.</p>
  <p style="font-size:10px; word-break:break-all;">Empreinte SHA-256 du contenu signé :<br><span class="b">{{ $certificat['empreinte'] }}</span></p>
@endif
