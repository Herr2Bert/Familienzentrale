"""Neue Version bauen und eintragen: python3 veroeffentlichen.py 1.6 "Was ist neu" "Noch etwas"
Danach einchecken und auf main hochladen. Die Familienzentrale holt sie über Einstellungen, Update."""
import hashlib, json, os, shutil, subprocess, sys
hier = os.path.dirname(os.path.abspath(__file__)); v, neu = sys.argv[1], sys.argv[2:]
ziel = f'{hier}/versionen/index-{v}.php'
if os.path.exists(ziel): sys.exit(f'Version {v} gibt es schon. Bitte eine höhere Nummer nehmen.')
subprocess.run([sys.executable, 'bau.py', v], cwd=f'{hier}/quelle', check=True)
shutil.move(f'{hier}/aus/index.php', ziel); os.rmdir(f'{hier}/aus')
subprocess.run(['php', '-l', ziel], check=True)
sha = hashlib.sha256(open(ziel, 'rb').read()).hexdigest()
json.dump({'version': v, 'sha256': sha, 'neu': neu}, open(f'{hier}/version.json', 'w'), ensure_ascii=False, indent=1)
print('Version', v, sha)
