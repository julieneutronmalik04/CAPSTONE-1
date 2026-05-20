const fs = require('fs');

// 1. login.html
let loginHtml = fs.readFileSync('c:\\xampp\\htdocs\\gcst-system\\frontend\\login.html', 'utf8');

// Replace using regex to avoid whitespace issues
loginHtml = loginHtml.replace(
  /<div class="form-input-wrap">\s*<input class="form-input" type="password" id="password"\s*placeholder="Enter your password"\s*autocomplete="current-password"\/>\s*<svg class="form-input-icon" viewBox="0 0 24 24">\s*<rect x="3" y="11" width="18" height="11" rx="2"\/>\s*<path d="M7 11V7a5 5 0 0110 0v4"\/>\s*<\/svg>\s*<\/div>/,
  `<div class="form-input-wrap" style="position: relative;">
            <input class="form-input" type="password" id="password"
              placeholder="Enter your password"
              autocomplete="current-password" style="padding-right: 40px;"/>
            <svg class="form-input-icon" viewBox="0 0 24 24">
              <rect x="3" y="11" width="18" height="11" rx="2"/>
              <path d="M7 11V7a5 5 0 0110 0v4"/>
            </svg>
            <span id="togglePasswordBtn" style="position: absolute; right: 12px; top: 50%; transform: translateY(-50%); cursor: pointer; color: #6b7280; z-index: 10;" onclick="const p=document.getElementById('password'); const i=this.querySelector('i'); if(p.type==='password'){p.type='text';i.classList.remove('fa-eye');i.classList.add('fa-eye-slash');}else{p.type='password';i.classList.remove('fa-eye-slash');i.classList.add('fa-eye');}">
              <i class="fa-regular fa-eye"></i>
            </span>
          </div>`
);

fs.writeFileSync('c:\\xampp\\htdocs\\gcst-system\\frontend\\login.html', loginHtml);

// 2. script.js
let scriptJs = fs.readFileSync('c:\\xampp\\htdocs\\gcst-system\\backend\\js\\script.js', 'utf8');

scriptJs = scriptJs.replace(/async function loadAnalytics\(\) \{\s*setChartDefaults\(\);\s*const data = await api\.get\(API\.analytics\);/g, `async function loadAnalytics(period = 'day') {
        setChartDefaults();
        const data = await api.get(API.analytics, { period: period });`);

scriptJs = scriptJs.replace(/window\.loadAdminAnalytics = loadAnalytics;\s*\/\/ Handle "See All" links/g, `window.loadAdminAnalytics = loadAnalytics;

      // Chart Toggle Buttons
      document.querySelectorAll('.chart-toggle-buttons .toggle-btn').forEach(btn => {
        btn.addEventListener('click', function() {
          const container = this.closest('.chart-toggle-buttons');
          if (container) {
            container.querySelectorAll('.toggle-btn').forEach(b => b.classList.remove('active'));
          }
          this.classList.add('active');
          loadAnalytics(this.dataset.period);
        });
      });

      // Handle "See All" links`);

fs.writeFileSync('c:\\xampp\\htdocs\\gcst-system\\backend\\js\\script.js', scriptJs);
console.log('Done script execution');