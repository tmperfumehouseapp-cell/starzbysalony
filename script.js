// TODO: replace with the real WhatsApp number (country code, digits only)
const WA_NUMBER = "910000000000";
const link = (text) => `https://wa.me/${WA_NUMBER}?text=${encodeURIComponent(text)}`;
document.getElementById("wa").href = link("Hi, I'd like to know more about Starz by Salony perfumes.");
document.querySelectorAll("[data-order]").forEach((b) => {
  b.href = link(`Hi, I'd like to order: ${b.dataset.order}`);
  b.target = "_blank";
  b.rel = "noopener";
});
document.getElementById("y").textContent = new Date().getFullYear();
