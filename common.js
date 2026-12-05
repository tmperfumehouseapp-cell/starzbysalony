(function () {
  const C = window.SITE_CONFIG;
  const $ = (s, r = document) => r.querySelector(s);
  const $$ = (s, r = document) => [...r.querySelectorAll(s)];
  const money = (n) => C.currency + Number(n || 0).toLocaleString("en-IN");
  const esc = (s) => String(s ?? "").replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
  const wa = (t) => `https://wa.me/${C.whatsapp}?text=${encodeURIComponent(t)}`;

  /* ---------- products ---------- */
  // Maps admin-API field names onto the names this site uses.
  const norm = (p) => ({
    id: String(p.id ?? p.slug ?? p.sku),
    title: p.title ?? p.name ?? "Untitled",
    category: p.category ?? "Jewellery",
    price: Number(p.price ?? p.selling_price ?? 0),
    compare: Number(p.comparePrice ?? p.mrp ?? 0) || 0,
    images: p.images ?? p.image_urls ?? (p.image ? [p.image] : []),
    desc: p.description ?? "",
    specs: p.specs ?? {},
    inStock: p.inStock ?? p.in_stock ?? true,
    featured: !!p.featured,
  });
  let _cache;
  async function fetchList(url) {
    const r = await fetch(url, { cache: "no-store" });
    if (!r.ok) throw new Error(url + " " + r.status);
    const d = await r.json();
    return (Array.isArray(d) ? d : d.products || []).map(norm);
  }
  async function loadProducts() {
    if (_cache) return _cache;
    let list = [];
    try { list = await fetchList(C.productsUrl); } catch (e) { console.warn("Admin product feed not available", e); }
    if (!list.length && C.demoFallback) {
      try { list = await fetchList("data/products.json"); } catch (e) { console.error("Could not load demo products", e); }
    }
    return (_cache = list);
  }
  const art = (p) => {
    const svg = `<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 400 400'><defs><linearGradient id='g' x1='0' y1='0' x2='1' y2='1'><stop offset='0' stop-color='#f3ece4'/><stop offset='1' stop-color='#dccdbd'/></linearGradient></defs><rect width='400' height='400' fill='url(#g)'/><text x='200' y='235' text-anchor='middle' font-size='150' fill='#8d0b0b' opacity='.85' font-family='serif'>✦</text></svg>`;
    return "data:image/svg+xml;utf8," + encodeURIComponent(svg);
  };
  const img = (p, i = 0) => p.images[i] || art(p);
  const discount = (p) => (p.compare > p.price ? Math.round((1 - p.price / p.compare) * 100) : 0);
  const card = (p) => `<article class="card pcard reveal in">
    <a href="product.html?id=${encodeURIComponent(p.id)}" class="thumb">
      <img src="${esc(img(p))}" alt="${esc(p.title)}" loading="lazy">
      ${!p.inStock ? '<span class="tag soldout">Sold out</span>' : discount(p) ? `<span class="tag">${discount(p)}% off</span>` : ""}
    </a>
    <h3><a href="product.html?id=${encodeURIComponent(p.id)}">${esc(p.title)}</a></h3>
    <div class="price">${money(p.price)}${p.compare > p.price ? ` <s>${money(p.compare)}</s>` : ""}</div>
  </article>`;

  /* ---------- cart ---------- */
  const KEY = "sbs_cart";
  const getCart = () => { try { return JSON.parse(localStorage.getItem(KEY)) || []; } catch { return []; } };
  const setCart = (c) => { localStorage.setItem(KEY, JSON.stringify(c)); badge(); };
  const cartAdd = (id, qty = 1) => {
    const c = getCart(), l = c.find((x) => x.id === id);
    l ? (l.qty += qty) : c.push({ id, qty }); setCart(c);
  };
  const cartCount = () => getCart().reduce((a, l) => a + l.qty, 0);
  function badge() { $$(".cart-count").forEach((b) => { const n = cartCount(); b.textContent = n; b.style.display = n ? "inline-flex" : "none"; }); }

  /* ---------- shared header / footer ---------- */
  const page = document.body.dataset.page;
  $("#site-header").outerHTML = `<header class="nav" id="nav">
    <a href="index.html" class="logo"><img src="assets/mark.png" alt="${esc(C.brand)} logo"><div>Starz <span>by Salony</span></div></a>
    <button class="burger" id="burger" aria-label="Menu"><i></i><i></i><i></i></button>
    <nav id="menu">
      <a href="index.html">Home</a>
      <a href="collection.html">Collection</a>
      <a href="index.html#story">About</a>
      <a href="index.html#contact">Contact</a>
      <a href="cart.html" class="nav-cta">Cart <span class="cart-count"></span></a>
    </nav>
  </header>`;
  $("#site-footer").outerHTML = `<footer>
    <div class="logo"><img src="assets/mark.png" alt=""><div>Starz <span>by Salony</span></div></div>
    <p class="flinks"><a href="collection.html">Collection</a><a href="terms.html">Terms &amp; Conditions</a><a href="privacy.html">Privacy Policy</a><a href="shipping-policy.html">Shipping Policy</a><a href="refund-policy.html">Refund Policy</a></p>
    <p>© ${new Date().getFullYear()} Starz by Salony. All rights reserved.</p>
  </footer>
  <a class="float-wa" href="${wa("Hi, I'd like to know more about Starz by Salony jewellery.")}" target="_blank" rel="noopener" aria-label="WhatsApp"><svg viewBox="0 0 32 32" width="28" height="28" fill="#fff"><path d="M16 3C9.4 3 4 8.3 4 14.9c0 2.3.7 4.5 1.9 6.3L4 29l8-2.1c1.7.9 3.9 1.4 4 1.4 6.6 0 12-5.3 12-11.9S22.6 3 16 3zm0 21.7c-1.9 0-3.7-.5-5.2-1.5l-.4-.2-4.700 1.200 1.300-4.600-.3-.5C5.700 17.900 5.200 16.400 5.200 14.900 5.200 9 10 4.200 16 4.200S26.800 9 26.800 14.900 22 24.700 16 24.700z"/></svg></a>`;
  const nav = $("#nav"), menu = $("#menu");
  addEventListener("scroll", () => nav.classList.toggle("solid", scrollY > 40));
  $("#burger").onclick = () => menu.classList.toggle("open");
  menu.addEventListener("click", (e) => { if (e.target.closest("a")) menu.classList.remove("open"); });
  badge();

  /* ---------- pages ---------- */
  const qs = new URLSearchParams(location.search);
  const pages = {
    async home() {
      const ps = await loadProducts();
      const cats = [...new Set(ps.map((p) => p.category))];
      $("#cats").innerHTML = cats.map((c) => `<a class="cat" href="collection.html?cat=${encodeURIComponent(c)}"><b>✦</b><span>${esc(c)}</span></a>`).join("");
      const feat = ps.filter((p) => p.featured);
      $("#featured").innerHTML = (feat.length ? feat : ps).slice(0, 4).map(card).join("");
      const wl = wa("Hi, I'd like to know more about Starz by Salony jewellery.");
      $$(".wa-link").forEach((a) => (a.href = wl));
    },
    async collection() {
      const ps = await loadProducts();
      const cats = ["All", ...new Set(ps.map((p) => p.category))];
      let cat = qs.get("cat") || "All", sort = "featured", q = "";
      $("#filters").innerHTML = cats.map((c) => `<button class="chip" data-c="${esc(c)}">${esc(c)}</button>`).join("");
      const draw = () => {
        $$(".chip").forEach((b) => b.classList.toggle("active", b.dataset.c === cat));
        let list = ps.filter((p) => (cat === "All" || p.category === cat) && p.title.toLowerCase().includes(q));
        if (sort === "low") list.sort((a, b) => a.price - b.price);
        if (sort === "high") list.sort((a, b) => b.price - a.price);
        if (sort === "featured") list.sort((a, b) => b.featured - a.featured);
        $("#count").textContent = list.length + (list.length === 1 ? " product" : " products");
        $("#grid").innerHTML = list.length ? list.map(card).join("") : '<p class="empty">No products found.</p>';
      };
      $("#filters").onclick = (e) => { const b = e.target.closest(".chip"); if (b) { cat = b.dataset.c; draw(); } };
      $("#sort").onchange = (e) => { sort = e.target.value; draw(); };
      $("#search").oninput = (e) => { q = e.target.value.trim().toLowerCase(); draw(); };
      draw();
    },
    async product() {
      const ps = await loadProducts();
      const p = ps.find((x) => x.id === qs.get("id"));
      const box = $("#product");
      if (!p) { box.innerHTML = '<p class="empty">Product not found. <a href="collection.html">Back to collection</a></p>'; return; }
      document.title = `${p.title} — ${C.brand}`;
      const imgs = p.images.length ? p.images : [null];
      const specs = Object.entries(p.specs || {});
      box.innerHTML = `<div class="gallery"><img id="main" src="${esc(img(p))}" alt="${esc(p.title)}">
          ${imgs.length > 1 ? `<div class="thumbs">${p.images.map((s, i) => `<img src="${esc(s)}" data-i="${i}" alt="">`).join("")}</div>` : ""}</div>
        <div class="info">
          <p class="eyebrow dark">${esc(p.category)}</p>
          <h1>${esc(p.title)}</h1>
          <div class="price big">${money(p.price)}${p.compare > p.price ? ` <s>${money(p.compare)}</s> <em>${discount(p)}% off</em>` : ""}</div>
          <p class="desc">${esc(p.desc)}</p>
          ${specs.length ? `<table class="specs">${specs.map(([k, v]) => `<tr><th>${esc(k)}</th><td>${esc(v)}</td></tr>`).join("")}</table>` : ""}
          ${p.inStock ? `<div class="qty"><button id="m">−</button><span id="q">1</span><button id="pl">+</button></div>
            <div class="actions"><button class="btn" id="add">Add to cart</button>
            <a class="btn ghost-dark" target="_blank" rel="noopener" href="${wa("Hi, I'd like to order: " + p.title + " (" + money(p.price) + ")")}">Order on WhatsApp</a></div>
            <p id="added" class="added"></p>` : '<p class="soldout-note">Currently sold out.</p>'}
        </div>`;
      $$(".thumbs img").forEach((t) => (t.onclick = () => ($("#main").src = t.src)));
      let n = 1;
      if (p.inStock) {
        $("#m").onclick = () => { n = Math.max(1, n - 1); $("#q").textContent = n; };
        $("#pl").onclick = () => { n++; $("#q").textContent = n; };
        $("#add").onclick = () => { cartAdd(p.id, n); $("#added").innerHTML = 'Added to cart. <a href="cart.html">View cart</a>'; };
      }
      const rel = ps.filter((x) => x.category === p.category && x.id !== p.id).slice(0, 4);
      $("#related").innerHTML = rel.length ? "<h2>You may also like</h2><div class='grid'>" + rel.map(card).join("") + "</div>" : "";
    },
    async cart() {
      const ps = await loadProducts();
      const draw = () => {
        const lines = getCart().map((l) => ({ ...l, p: ps.find((x) => x.id === l.id) })).filter((l) => l.p);
        const box = $("#cart");
        if (!lines.length) { box.innerHTML = '<p class="empty">Your cart is empty. <a href="collection.html">Continue shopping</a></p>'; return; }
        const total = lines.reduce((a, l) => a + l.p.price * l.qty, 0);
        const msg = "Hi, I'd like to order:\n" + lines.map((l) => `• ${l.p.title} × ${l.qty} = ${money(l.p.price * l.qty)}`).join("\n") + `\nTotal: ${money(total)}`;
        const pay = C.integrations.payment.provider;
        box.innerHTML = `<div class="lines">${lines.map((l) => `<div class="line">
            <img src="${esc(img(l.p))}" alt=""><div class="ltxt"><a href="product.html?id=${encodeURIComponent(l.p.id)}">${esc(l.p.title)}</a><div class="price">${money(l.p.price)}</div>
            <div class="qty"><button data-a="-" data-id="${esc(l.id)}">−</button><span>${l.qty}</span><button data-a="+" data-id="${esc(l.id)}">+</button><button class="rm" data-a="x" data-id="${esc(l.id)}">Remove</button></div></div>
            <b>${money(l.p.price * l.qty)}</b></div>`).join("")}</div>
          <div class="summary"><div class="row"><span>Subtotal</span><b>${money(total)}</b></div><p class="note">Shipping and taxes are confirmed at checkout.</p>
            <a class="btn" target="_blank" rel="noopener" href="${wa(msg)}">Order on WhatsApp</a>
            ${pay ? '<button class="btn dark" id="pay">Pay online</button>' : '<button class="btn dark" disabled title="Online payment is not set up yet">Pay online (coming soon)</button>'}</div>`;
        $("#pay") && ($("#pay").onclick = () => alert("Online payment: connect gateway here (" + pay + ")."));
      };
      $("#cart").onclick = (e) => {
        const b = e.target.closest("button[data-a]"); if (!b) return;
        const c = getCart(), l = c.find((x) => x.id === b.dataset.id); if (!l) return;
        if (b.dataset.a === "+") l.qty++; else if (b.dataset.a === "-") l.qty = Math.max(1, l.qty - 1); else c.splice(c.indexOf(l), 1);
        setCart(c); draw();
      };
      draw();
    },
    policy() {},
  };
  (pages[page] || (() => {}))();

  /* scroll reveal for static sections */
  const io = new IntersectionObserver((es) => es.forEach((e) => { if (e.isIntersecting) { e.target.classList.add("in"); io.unobserve(e.target); } }), { threshold: 0.12 });
  $$(".reveal:not(.in)").forEach((el) => io.observe(el));
})();
