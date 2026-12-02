{{-- filigrane repete sur chaque page (position fixed sous dompdf) : un exemplaire non
     signe ne doit jamais pouvoir passer pour le contrat definitif --}}
@if(!empty($projet))
  <div style="position:fixed; top:300px; left:0; right:0; text-align:center; transform:rotate(-30deg); font-size:64px; font-weight:bold; color:#d9d9d9; z-index:-1;">
    PROJET — NON SIGNÉ
  </div>
@endif
<div style="position:fixed; bottom:-40px; left:0; right:0; text-align:center; font-size:9px; color:#777;">
  {{ $reference }}@if(!empty($projet)) — exemplaire de travail, sans valeur contractuelle tant qu'il n'est pas signé par les deux parties @endif
</div>
