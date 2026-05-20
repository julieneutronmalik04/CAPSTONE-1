const fs = require('fs');
let content = fs.readFileSync('c:\\xampp\\htdocs\\gcst-system\\backend\\modules\\analytics.php', 'utf8');

content = content.replace(
  /WHERE res\.room_id = r\.id/,
  'WHERE (res.room_id = r.id OR res.room_code = r.room_code OR res.room_code = r.room_id)'
);

fs.writeFileSync('c:\\xampp\\htdocs\\gcst-system\\backend\\modules\\analytics.php', content);
console.log('done fixing query');