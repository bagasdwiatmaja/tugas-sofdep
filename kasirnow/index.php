<?php require 'config.php'; wajib_login(); wajib_izin('transaksi');
$pel = $pdo->query("SELECT id,nama,hp FROM pelanggan ORDER BY nama")->fetchAll();
head('Kasir'); ?>
<div class="bar"><b><?=h(setting('nama_toko'))?> <small>Sistem kasir</small></b><span><?=h(user()['nama'])?> · <?=user()['role']?>
<?php if (izin('laporan')): ?><a href="admin.php">Admin</a><?php endif; ?><a href="logout.php">Keluar</a></span></div>
<div class="grid">
 <section class="card"><h3>Cari produk</h3>
  <p>Cari barang dengan nama, SKU, atau scan barcode. Pilih produk untuk memasukkannya ke keranjang.</p>
  <input id="q" placeholder="Ketik nama produk atau scan barcode..." autofocus>
  <div id="hasil"></div>
 </section>
 <section class="card"><h3>Keranjang dan pembayaran</h3>
  <p>Periksa barang dan jumlahnya, lalu pilih metode pembayaran.</p>
  <table id="cart"><thead><tr><th>Item</th><th>Harga</th><th>Qty</th><th>Total</th><th></th></tr></thead><tbody></tbody></table>
  <div class="row"><div class="f"><label for="pel">Pelanggan</label><select id="pel"><option value="">Pelanggan umum</option>
   <?php foreach ($pel as $p): ?><option value="<?=$p['id']?>"><?=h($p['nama'].' '.$p['hp'])?></option><?php endforeach; ?></select></div></div>
  <div class="row"><div class="f"><label for="dt">Diskon transaksi</label><select id="dt"><option value="">Tanpa diskon</option><option value="PERSEN">Diskon %</option><option value="NOMINAL">Diskon Rp</option></select></div>
   <div class="f s"><label for="dn">Nilai</label><input id="dn" type="number" min="0" value="0"></div></div>
  <label for="pin">PIN supervisor</label><input id="pin" type="password" placeholder="Isi jika diskon butuh persetujuan admin/owner">
  <div id="tot"></div>
  <label>Pembayaran <span class="hint">(isi sesuai metode yang dipakai)</span></label>
  <div class="pay"><div><label for="tunai">Tunai</label><input id="tunai" type="number" min="0" placeholder="Rp"><button id="pas">Uang pas</button></div>
   <div><label for="transfer">Transfer</label><input id="transfer" type="number" min="0" placeholder="Rp"></div>
   <div><label for="qris">QRIS</label><input id="qris" type="number" min="0" placeholder="Rp"></div></div>
  <button id="bayar" class="big">Bayar</button>
 </section>
</div>
<script>
const CSRF='<?=csrf()?>', $=id=>document.getElementById(id);
const rp=n=>'Rp '+Math.round(n).toLocaleString('id-ID');
const esc=s=>String(s).replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
let cart=[], calc=null, hasil=[];

async function api(a,body){
  const r=await fetch('api.php?a='+a,{method:body?'POST':'GET',headers:{'Content-Type':'application/json','X-CSRF':CSRF},body:body?JSON.stringify(body):undefined});
  const d=await r.json(); if(d.error) throw new Error(d.error); return d;
}
const payload=()=>({items:cart.map(c=>({varian_id:c.id,qty:c.qty})),pelanggan_id:$('pel').value||null,diskon_tipe:$('dt').value||null,diskon_nilai:+$('dn').value||0});

async function cari(){
  const q=$('q').value.trim(); if(!q) return;
  try{
    hasil=await api('cari&q='+encodeURIComponent(q));
    if(hasil.length===1){ tambah(hasil[0]); $('q').value=''; $('hasil').innerHTML=''; return; }   // hasil scan barcode
    $('hasil').innerHTML=hasil.map((v,i)=>`<div class="item" data-i="${i}"><div><b>${esc(v.produk)} - ${esc(v.nama_varian)}</b><small>${esc(v.sku)} · stok ${v.stok}</small></div><span class="pr">${rp(v.harga_ecer)}</span></div>`).join('')||'<p class="empty">Produk tidak ditemukan</p>';
  }catch(e){alert(e.message)}
}
function tambah(v){
  const c=cart.find(x=>x.id===v.id); if(c) c.qty++; else cart.push({id:v.id,nama:v.produk+' '+v.nama_varian,qty:1});
  refresh();
}
async function refresh(){
  if(!cart.length){calc=null;return draw();}
  try{calc=await api('hitung',payload());}catch(e){calc=null;alert(e.message);}
  draw();
}
function draw(){
  const L=calc?calc.lines:[];
  $('cart').tBodies[0].innerHTML=!cart.length?'<tr><td colspan="5" class="empty">Keranjang masih kosong. Cari atau scan produk di sebelah kiri.</td></tr>':cart.map((c,i)=>{const l=L[i]||{harga:0,total:0};
    return `<tr><td>${esc(c.nama)}</td><td>${rp(l.harga)}</td><td><input class="qty" type="number" min="1" value="${c.qty}" data-i="${i}"></td><td>${rp(l.total)}</td><td><button data-del="${i}">✕</button></td></tr>`}).join('');
  $('tot').innerHTML=calc?`<div class="r"><span>Subtotal</span><span>${rp(calc.subtotal)}</span></div><div class="r"><span>Diskon</span><span>-${rp(calc.diskon)}</span></div><div class="r"><span>PPN</span><span>${rp(calc.pajak)}</span></div><div class="r"><span>Pembulatan</span><span>${rp(calc.pembulatan)}</span></div><div class="r tt"><span>Total bayar</span><b>${rp(calc.total)}</b></div>`:'<div class="r tt"><span>Total bayar</span><b>Rp 0</b></div>';
}
$('q').onkeydown=e=>{if(e.key==='Enter')cari()};
$('hasil').onclick=e=>{const el=e.target.closest('.item'); if(el) tambah(hasil[el.dataset.i]);};
$('cart').onchange=e=>{if(e.target.dataset.i!==undefined){cart[e.target.dataset.i].qty=Math.max(1,+e.target.value||1);refresh();}};
$('cart').onclick=e=>{if(e.target.dataset.del!==undefined){cart.splice(e.target.dataset.del,1);refresh();}};
['pel','dt','dn'].forEach(i=>$(i).onchange=refresh);
$('pas').onclick=()=>{if(calc)$('tunai').value=calc.total};

$('bayar').onclick=async()=>{
  if(!calc) return alert('Keranjang kosong');
  const p=[['TUNAI','tunai'],['TRANSFER','transfer'],['QRIS','qris']].map(([m,id])=>({metode:m,jumlah:+$(id).value||0})).filter(x=>x.jumlah>0);
  try{
    const r=await api('checkout',{...payload(),pembayaran:p,supervisor_pin:$('pin').value});
    alert('Transaksi '+r.no_struk+' berhasil\nKembalian: '+rp(r.kembalian));
    window.open('struk.php?id='+r.id,'_blank');
    cart=[];calc=null;['tunai','transfer','qris','pin'].forEach(i=>$(i).value='');$('dn').value=0;$('dt').value='';draw();$('q').focus();
  }catch(e){alert(e.message)}
};
draw();
</script></body></html>
