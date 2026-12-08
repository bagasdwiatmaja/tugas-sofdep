<?php require 'config.php'; wajib_login(); wajib_izin('transaksi');
$pel = $pdo->query("SELECT id,nama,hp FROM pelanggan ORDER BY nama")->fetchAll();
head('Kasir'); ?>
<div class="bar"><b><?=h(setting('nama_toko'))?> <small style="font-size:11px;font-weight:500;color:#b9c8ee">SISTEM KASIR</small></b><span><?php if (!empty(user()['foto'])): ?><img class="avatar" src="<?=h(user()['foto'])?>" alt="Profil"><?php endif; ?><?=h(user()['nama'])?> · <?=user()['role']?>
<a href="pengaturan.php">Pengaturan</a><?php if (izin('laporan')): ?><a href="admin.php">Admin</a><?php endif; ?><a href="logout.php">Keluar</a></span></div>
<div class="grid">
 <section class="card">
  <p style="color:#718096;margin:0 0 12px">Cari barang dengan nama, SKU, atau scan barcode. Pilih produk untuk memasukkannya ke keranjang.</p>
  <input id="q" placeholder="Ketik nama produk atau scan barcode..." autofocus>
  <div id="hasil"></div>
 </section>
 <section class="card">
  <p style="color:#718096;margin:0 0 12px">Periksa barang dan jumlahnya, lalu pilih metode pembayaran.</p>
  <table id="cart"><thead><tr><th>Item</th><th>Harga</th><th>Qty</th><th>Total</th><th></th></tr></thead><tbody></tbody></table>
  <label for="pel" style="display:block;font-weight:700;margin-top:14px">Pelanggan</label><select id="pel"><option value="">Pelanggan umum</option>
   <?php foreach ($pel as $p): ?><option value="<?=$p['id']?>"><?=h($p['nama'].' '.$p['hp'])?></option><?php endforeach; ?></select><br>
  <label for="dt" style="display:block;font-weight:700;margin-top:8px">Diskon transaksi</label><select id="dt"><option value="">Tanpa diskon</option><option value="PERSEN">Diskon %</option><option value="NOMINAL">Diskon Rp</option></select>
  <input id="dn" type="number" min="0" value="0" style="width:90px">
  <input id="pin" type="password" placeholder="PIN admin/owner jika diminta">
  <div id="tot" style="margin:10px 0"></div>
  <label style="display:block;font-weight:700;margin:14px 0 4px">Pembayaran (isi sesuai metode yang digunakan)</label><input id="tunai" type="number" min="0" placeholder="Tunai (Rp)"><button id="pas">Uang pas</button>
  <input id="transfer" type="number" min="0" placeholder="Transfer (Rp)"><input id="qris" type="number" min="0" placeholder="QRIS (Rp)"><br>
  <button id="bayar" class="big" style="width:100%;background:#16a34a;color:#fff;border:0">BAYAR</button>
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
    if(hasil.length===1 && /^\d{8,}$/.test(q)){ tambah(hasil[0]); $('q').value=''; $('hasil').innerHTML=''; return; }   // hasil scan barcode
    $('hasil').innerHTML=hasil.map((v,i)=>`<div class="item" data-i="${i}">${v.gambar?`<img class=\"product-photo\" src=\"${esc(v.gambar)}\" alt=\"\">`:''}<b>${esc(v.produk)} - ${esc(v.nama_varian)}</b><br><small>${esc(v.sku)} · stok ${v.stok} · ${rp(v.harga_ecer)}</small></div>`).join('')||'Tidak ditemukan';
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
  $('cart').tBodies[0].innerHTML=cart.map((c,i)=>{const l=L[i]||{harga:0,total:0};
    return `<tr><td>${esc(c.nama)}</td><td>${rp(l.harga)}</td><td><input class="qty" type="number" min="1" value="${c.qty}" data-i="${i}"></td><td>${rp(l.total)}</td><td><button data-del="${i}">✕</button></td></tr>`}).join('');
  $('tot').innerHTML=calc?`Subtotal ${rp(calc.subtotal)}<br>Diskon -${rp(calc.diskon)}<br>PPN ${rp(calc.pajak)}<br>Pembulatan ${rp(calc.pembulatan)}<br><b class="big">TOTAL ${rp(calc.total)}</b>`:'Keranjang kosong';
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
