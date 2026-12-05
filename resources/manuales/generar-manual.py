#!/usr/bin/env python3
"""
Genera el PDF descargable de cada manual de la zona «Entrenamiento».

MÉTODO DE LA CASA — no se inventa otra cadena de generación. Es el mismo
generador que ya se probó en otro sistema de la familia: capturas en base64 →
HTML autocontenido → PDF por Chrome headless, y SOLO biblioteca estándar. Lo que
cambia respecto de aquel es de dónde sale el texto:

  · Aquel leía UN `secciones.json` plano (un manual único, general).
  · Aquí lee el `manual.json` de CADA carpeta de `resources/manuales/`, porque el
    plan del 29-ago pide cuadernillos POR PERFIL, no un manual único.

Se conservan tal cual las dos decisiones que hacían útil al original:
  1. Las imágenes van EMBEBIDAS en base64 — el PDF no depende de rutas ni de que
     las capturas sigan existiendo donde estaban.
  2. El PDF se genera AQUÍ y se COMMITEA. No se produce en cada descarga: eso
     obligaría a llevar Chrome dentro del contenedor de producción para servir un
     archivo que solo cambia cuando cambia el manual.

Uso:
    python3 resources/manuales/generar-manual.py            # todos los manuales
    python3 resources/manuales/generar-manual.py <slug> …   # solo esos

Sale: resources/manuales/<slug>/MANUAL-<slug>.pdf
"""

import base64
import html
import json
import pathlib
import shutil
import subprocess
import sys
import tempfile

BASE = pathlib.Path(__file__).parent

# Extensiones admitidas para las capturas. El SVG está en la lista porque las
# capturas de EJEMPLO son maquetas vectoriales (diffeables en el repo); las reales
# del recorrido serán .png o .jpg.
MIME = {
    '.png': 'image/png',
    '.jpg': 'image/jpeg',
    '.jpeg': 'image/jpeg',
    '.webp': 'image/webp',
    '.svg': 'image/svg+xml',
}

# Chrome headless: se prueban los nombres habituales y se usa el primero que exista.
CHROMES = ['google-chrome', 'google-chrome-stable', 'chromium', 'chromium-browser',
           '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome']


def buscar_chrome():
    return next((c for c in CHROMES if shutil.which(c) or pathlib.Path(c).exists()), None)


def e(texto) -> str:
    """Escapa a HTML. El manual lo escribe una persona, no un programa: si alguien
    pega un `<` en un paso, el PDF no debe romperse ni ejecutar nada."""
    return html.escape(str(texto or ''))


def img64(carpeta: pathlib.Path, nombre: str) -> str:
    if not nombre:
        return ''
    ruta = carpeta / 'capturas' / nombre
    if not ruta.exists():
        return ''
    mime = MIME.get(ruta.suffix.lower())
    if not mime:
        return ''
    return f'data:{mime};base64,' + base64.b64encode(ruta.read_bytes()).decode()


def bloque_capitulo(carpeta: pathlib.Path, i: int, cap: dict) -> str:
    pasos = ''.join(f'<li>{e(p)}</li>' for p in cap.get('pasos', []))
    fallos = ''.join(
        f'<li><b>{e(f.get("problema"))}</b><br>{e(f.get("solucion"))}</li>'
        for f in cap.get('si_algo_sale_mal', [])
    )
    img = img64(carpeta, cap.get('captura', ''))
    if img:
        pie = f'<p class="pie">{e(cap.get("captura_pie"))}</p>' if cap.get('captura_pie') else ''
        imagen = f'<img src="{img}" alt="{e(cap.get("titulo"))}">{pie}'
    else:
        imagen = '<p class="sin">[captura pendiente del recorrido]</p>'

    return f'''
    <section id="{e(cap.get('id') or f'cap-{i:02d}')}">
      <h2>{i}. {e(cap.get('titulo'))}</h2>
      {f'<p class="ruta">Dónde: <code>{e(cap["ruta"])}</code></p>' if cap.get('ruta') else ''}
      {f'<p>{e(cap["descripcion"])}</p>' if cap.get('descripcion') else ''}
      {f'<ol class="pasos">{pasos}</ol>' if pasos else ''}
      {imagen}
      {f'<div class="mal"><h3>Si algo sale mal</h3><ul>{fallos}</ul></div>' if fallos else ''}
    </section>'''


def generar(carpeta: pathlib.Path) -> pathlib.Path:
    datos = json.loads((carpeta / 'manual.json').read_text(encoding='utf-8'))
    slug = datos['slug']
    capitulos = datos.get('capitulos', [])

    indice = ''.join(
        f'<li><a href="#{e(c.get("id") or f"cap-{i:02d}")}">{e(c.get("titulo"))}</a></li>'
        for i, c in enumerate(capitulos, 1)
    )
    cuerpo = ''.join(bloque_capitulo(carpeta, i, c) for i, c in enumerate(capitulos, 1))

    flujo = datos.get('flujo') or {}
    bloque_flujo = ''
    if flujo.get('recibe_de') or flujo.get('entrega_a'):
        bloque_flujo = f'''<div class="flujo"><h3>Su lugar en el flujo</h3>
        <p><b>Recibe de:</b> {e(flujo.get('recibe_de'))}</p>
        <p><b>Entrega a:</b> {e(flujo.get('entrega_a'))}</p></div>'''

    aviso_ejemplo = (
        '<p class="aviso">⚠ Este cuadernillo está marcado como <b>EJEMPLO / BORRADOR</b>: '
        'su contenido definitivo lo produce el recorrido con capturas del sistema.</p>'
        if datos.get('ejemplo') else ''
    )

    doc = f'''<!DOCTYPE html>
<html lang="es"><head><meta charset="utf-8"><title>{e(datos.get('titulo'))}</title>
<style>
  @page {{ size: letter; margin: 16mm 14mm; }}
  * {{ box-sizing: border-box; margin: 0; padding: 0; }}
  body {{ font-family: 'Helvetica Neue', Arial, sans-serif; color: #3c414b; font-size: 11px; line-height: 1.5; }}
  .portada {{ height: 90vh; display: flex; flex-direction: column; justify-content: center; text-align: center; page-break-after: always; }}
  .portada h1 {{ font-size: 26px; margin-bottom: 6px; }}
  .portada .sub {{ color: #0f766e; text-transform: uppercase; letter-spacing: 3px; font-size: 11px; }}
  .portada .meta {{ margin-top: 30px; color: #5b6472; font-size: 10px; }}
  .indice {{ page-break-after: always; }}
  .indice h2 {{ margin-bottom: 8px; }}
  .indice ol {{ padding-left: 18px; }}
  .indice li {{ margin-bottom: 3px; }}
  .indice a {{ color: #3c414b; text-decoration: none; }}
  section {{ page-break-before: always; }}
  h2 {{ font-size: 15px; border-bottom: 2px solid #0f766e; padding-bottom: 4px; margin-bottom: 6px; }}
  h3 {{ font-size: 12px; margin-bottom: 4px; }}
  .ruta {{ color: #5b6472; font-size: 10px; margin-bottom: 6px; }}
  code {{ background: #f4f7f7; padding: 1px 5px; border-radius: 3px; font-size: 10px; }}
  .pasos {{ margin: 8px 0 8px 20px; }}
  .pasos li {{ margin-bottom: 3px; }}
  img {{ width: 100%; margin-top: 10px; border: 1px solid #d6dbe1; border-radius: 4px; }}
  .pie {{ color: #5b6472; font-size: 10px; margin-top: 4px; font-style: italic; }}
  .sin {{ color: #b42318; font-style: italic; }}
  .aviso {{ background: #fffbeb; border: 1px solid #fde68a; padding: 8px 10px; border-radius: 4px; margin-top: 14px; font-size: 10px; }}
  .flujo {{ background: #f0fdfa; border: 1px solid #99f6e4; padding: 8px 10px; border-radius: 4px; margin-top: 14px; }}
  .flujo p {{ margin-top: 3px; }}
  .mal {{ background: #fff7ed; border: 1px solid #fed7aa; padding: 8px 10px; border-radius: 4px; margin-top: 12px; page-break-inside: avoid; }}
  .mal ul {{ margin-left: 16px; }}
  .mal li {{ margin-bottom: 4px; }}
</style></head><body>

<div class="portada">
  <p class="sub">Manual de operación</p>
  <h1>{e(datos.get('titulo'))}</h1>
  <p class="sub" style="margin-top:10px">{e(datos.get('subtitulo'))}</p>
  <p class="meta">Versión del contenido: {e(datos.get('version'))}<br>
  Capturas tomadas con pacientes de demostración: son ficticios, igual que los precios.</p>
</div>

<div class="indice">
  <h2>{e(datos.get('titulo'))}</h2>
  <p>{e(datos.get('resumen'))}</p>
  {bloque_flujo}
  <h3 style="margin-top:14px">Contenido</h3>
  <ol>{indice}</ol>
  {aviso_ejemplo}
  <p class="aviso">Este manual es una guía de pantallas: qué es cada módulo y cómo se usa en el
  día a día. No sustituye la capacitación ni los procedimientos clínicos de la clínica.</p>
</div>

{cuerpo}

</body></html>'''

    html_path = carpeta / f'MANUAL-{slug}.html'
    pdf_path = carpeta / f'MANUAL-{slug}.pdf'
    html_path.write_text(doc, encoding='utf-8')

    chrome = buscar_chrome()
    if not chrome:
        print(f'  ! {slug}: no hay Chrome headless; queda el HTML en {html_path.name}')
        return html_path

    # Perfil temporal propio y sin «code sign clone»: así Chrome no lee los datos del Chrome
    # de la persona ni se copia a sí mismo. Si lo lanza un agente, macOS bloquea las dos cosas
    # y avisa a nombre de python3 («modificar apps», «datos de otras apps»).
    with tempfile.TemporaryDirectory(prefix='chrome-manual-') as perfil:
        subprocess.run([
            chrome, '--headless', '--disable-gpu', '--no-sandbox',
            '--user-data-dir=' + perfil, '--disable-features=MacAppCodeSignClone',
            '--print-to-pdf=' + str(pdf_path),
            '--no-pdf-header-footer',
            str(html_path),
        ], check=True, capture_output=True)

    # El HTML es un intermedio: el artefacto que se commitea y se descarga es el PDF.
    html_path.unlink()
    print(f'  ✓ {slug}: {pdf_path.name} ({pdf_path.stat().st_size / 1024:.0f} KB, {len(capitulos)} capítulos)')
    return pdf_path


def main() -> int:
    pedidos = sys.argv[1:]
    carpetas = sorted(d for d in BASE.iterdir() if d.is_dir() and (d / 'manual.json').exists())
    if pedidos:
        carpetas = [d for d in carpetas if d.name in pedidos]
        faltantes = set(pedidos) - {d.name for d in carpetas}
        for f in faltantes:
            print(f'  ! no existe resources/manuales/{f}/manual.json')

    if not carpetas:
        print('No hay manuales que generar.')
        return 1

    for carpeta in carpetas:
        generar(carpeta)
    return 0


if __name__ == '__main__':
    raise SystemExit(main())
