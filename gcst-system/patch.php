<?php
$file = 'backend/js/script.js';
$content = file_get_contents($file);

$target = "          if (cur) sel.value = cur;\r\n        }\r\n      }";
if (strpos($content, $target) === false) {
    $target = "          if (cur) sel.value = cur;\n        }\n      }";
}

$replacement = <<<EOF
          if (cur) sel.value = cur;
        }

        const facResGrid = document.getElementById('facultyReserveRoomsGrid');
        if (facResGrid) {
          if (!allRooms.length) {
            facResGrid.innerHTML = '<div class="room-grid-empty">No rooms found</div>';
          } else {
            facResGrid.innerHTML = allRooms.map(r => {
              const status = r.status.toLowerCase();
              const statusClass = status === 'occupied' ? 'occupied' : status === 'available' ? 'available' : 'maintenance';
              const titleText = \`Click to select \${r.room_id} (\${r.status})\`;
              return \`<div class="room-item \${statusClass}" style="cursor:pointer" title="\${titleText}" onclick="document.getElementById('resRoomSelect').value = '\${r.room_id}'">\${r.room_id}</div>\`;
            }).join('');
          }
        }
      }
EOF;

$content = str_replace($target, $replacement, $content);
file_put_contents($file, $content);
echo "Done patching script.js\n";