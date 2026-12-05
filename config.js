// Site settings. Edit here. Public values only: NEVER put secret keys in this file.
window.SITE_CONFIG = {
  brand: "Starz by Salony",
  currency: "₹",
  whatsapp: "910000000000", // TODO: real number, country code, digits only

  // Products come from the admin panel API when apiBase is set.
  // While apiBase is empty, the demo products in data/products.json are used.
  apiBase: "",                 // e.g. "https://admin.example.com"
  productsPath: "/api/products",

  // Third-party integrations. Left empty on purpose: each brand has its own.
  integrations: {
    payment:   { provider: "", publicKey: "" },        // e.g. razorpay, cashfree
    shipping:  { provider: "", pincodeCheck: false },  // e.g. shiprocket
    analytics: { ga4: "", metaPixel: "" },
  },
};
