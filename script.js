// TODO: replace with the real WhatsApp number (country code, digits only, no +)
const WA_NUMBER = "910000000000";

// TODO: edit your products here. type: perfume | attar | gift. Leave price "" to hide it.
const PRODUCTS = [
  { name: "Royal Oud", type: "perfume", note: "Deep, woody, warm.", price: "" },
  { name: "Rose Noor", type: "perfume", note: "Fresh Taif rose and musk.", price: "" },
  { name: "Midnight Amber", type: "perfume", note: "Sweet amber and vanilla.", price: "" },
  { name: "Jannat Attar", type: "attar", note: "Alcohol-free floral oil.", price: "" },
  { name: "Mukhallat Attar", type: "attar", note: "Rich blend of oud and spice.", price: "" },
  { name: "Signature Gift Set", type: "gift", note: "Three attars in a luxe box.", price: "" },
];

const LABEL = { perfume: "Perfume", attar: "Attar", gift: "Gift Set" };
const wa = (t) => `https://wa.me/${WA_NUMBER}?text=${encodeURIComponent(t)}`;
const bottleSVG = (i) => {
  const c = ["#c9a45c", "#d9a0a0", "#8a5a2b", "#b8a36a", "#6b4a2b", "#c9a45c"][i % 6];
  return `<svg viewBox="0 0 80 140"><rect x="30" y="4" width="20" height="16" rx="3" fill="#14110f"/><rect x="34" y="20" width="12" height="10" fill="#bbb"/><rect x="10" y="30" width="60" height="100" rx="14" fill="${c}" opacity=".9"/><rect x="16" y="38" width="10" height="84" rx="5" fill="#fff" opacity=".28"/><text x="40" y="86" text-anchor="middle" font-size="14" fill="#14110f" font-family="serif">✦</text></svg>`;
};

const grid = document.getElementById("grid");
function render(f = "all") {
  grid.innerHTML = PRODUCTS.map((p, i) => ({ p, i }))
    .filter(({ p }) => f === "all" || p.type === f)
    .map(({ p, i }) => `<article class="card reveal">
      <span class="tag">${LABEL[p.type]}</span>
      <div class="bottle">${bottleSVG(i)}</div>
      <h3>${p.name}</h3><p>${p.note}</p>
      ${p.price ? `<div class="price">${p.price}</div>` : ""}
      <a class="btn small" target="_blank" rel="noopener" href="${wa("Hi, I'd like to order: " + p.name)}">Order</a>
    </article>`).join("");
  observe();
}
document.getElementById("filters").addEventListener("click", (e) => {
  const b = e.target.closest(".chip"); if (!b) return;
  document.querySelectorAll(".chip").forEach((c) => c.classList.toggle("active", c === b));
  render(b.dataset.f);
});

const io = new IntersectionObserver((es) => es.forEach((e) => {
  if (e.isIntersecting) { e.target.classList.add("in"); io.unobserve(e.target); }
}), { threshold: .12 });
function observe() { document.querySelectorAll(".reveal:not(.in)").forEach((el) => io.observe(el)); }
document.querySelectorAll(".section h2,.features>div,figure,details,.stats>div").forEach((el) => el.classList.add("reveal"));
render();

// Count-up stats
const cio = new IntersectionObserver((es) => es.forEach((e) => {
  if (!e.isIntersecting) return; cio.unobserve(e.target);
  const n = +e.target.dataset.n, s = e.target.dataset.s || ""; let v = 0;
  const t = setInterval(() => { v += Math.ceil(n / 40); if (v >= n) { v = n; clearInterval(t); } e.target.textContent = v + s; }, 30);
}));
document.querySelectorAll("[data-n]").forEach((el) => cio.observe(el));

// Nav
const nav = document.getElementById("nav"), menu = document.getElementById("menu");
addEventListener("scroll", () => nav.classList.toggle("solid", scrollY > 40));
document.getElementById("burger").onclick = () => menu.classList.toggle("open");
menu.addEventListener("click", (e) => { if (e.target.tagName === "A") menu.classList.remove("open"); });

// WhatsApp links + footer year
const hello = wa("Hi, I'd like to know more about Starz by Salony perfumes.");
document.getElementById("wa").href = hello;
document.getElementById("waf").href = hello;
document.getElementById("y").textContent = new Date().getFullYear();
