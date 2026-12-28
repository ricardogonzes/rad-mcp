<?php
/*
 * get_file: convierte un fichero adjunto de RAD en contenido que Claude puede leer.
 *  - imágenes → bloque "image" (reducidas si hace falta, el resultado de una herramienta no puede pasar de ~1 MB);
 *  - texto, CSV, JSON, XML, HTML → texto en UTF-8, por trozos (offset);
 *  - Word/Excel/PowerPoint (docx, xlsx, pptx) y OpenDocument (odt, ods, odp) → texto extraído con ZipArchive;
 *  - PDF → texto con pdftotext y, si no tiene texto (escaneado) o se piden páginas, imágenes de las páginas
 *    con pdftoppm (los dos son de poppler-utils; si no está instalado se avisa).
 * El ejecutor ya ha comprobado los permisos de RAD y que la ruta está dentro de files/<bd>/.
 */
if (!defined('MCP_RAD')) { http_response_code(404); exit; }

function mcp_file_cfg($k, $def) {
	$c = (array)mcp_cfg('files');
	return array_key_exists($k, $c) ? $c[$k] : $def;
}

/* Tope de lo que devolvemos en base64 (el resultado entero tiene que quedar por debajo de ~1 MB). */
function mcp_file_budget() { return (int)mcp_file_cfg('result_max_bytes', 900000); }

function mcp_file_mime($path, $name) {
	$m = '';
	if (function_exists('finfo_open')) { $fi = finfo_open(FILEINFO_MIME_TYPE); if ($fi) { $m = (string)finfo_file($fi, $path); finfo_close($fi); } }
	$ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
	$byext = array('docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
		'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
		'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
		'odt' => 'application/vnd.oasis.opendocument.text', 'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
		'odp' => 'application/vnd.oasis.opendocument.presentation', 'csv' => 'text/csv', 'md' => 'text/markdown',
		'json' => 'application/json', 'xml' => 'application/xml', 'svg' => 'image/svg+xml', 'pdf' => 'application/pdf');
	// finfo ve los docx/xlsx/odt como zip y los csv como text/plain: manda la extensión.
	if (isset($byext[$ext]) && ($m === '' || $m === 'application/zip' || $m === 'application/octet-stream' || strpos($m, 'text/') === 0 || $m === 'application/encrypted'))
		return $byext[$ext];
	return $m !== '' ? $m : 'application/octet-stream';
}

function mcp_file_kind($mime, $name) {
	$ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
	if (in_array($mime, array('image/jpeg', 'image/png', 'image/gif', 'image/webp'), true)) return 'image';
	if ($mime === 'application/pdf') return 'pdf';
	if (in_array($ext, array('docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp'), true)) return 'office';
	if ($mime === 'image/svg+xml') return 'text';
	if (strpos($mime, 'text/') === 0 || in_array($mime, array('application/json', 'application/xml', 'application/javascript', 'application/x-empty'), true)
		|| in_array($ext, array('txt', 'csv', 'tsv', 'md', 'json', 'xml', 'html', 'htm', 'log', 'ics', 'vcf', 'sql', 'ini', 'yaml', 'yml'), true)) return 'text';
	return 'other';
}

/* ---------------------------------------------------------------- texto */

function mcp_file_to_utf8($s) {
	if (substr($s, 0, 3) === "\xEF\xBB\xBF") $s = substr($s, 3);
	if (substr($s, 0, 2) === "\xFF\xFE" || substr($s, 0, 2) === "\xFE\xFF") return mb_convert_encoding(substr($s, 2), 'UTF-8', substr($s, 0, 2) === "\xFF\xFE" ? 'UTF-16LE' : 'UTF-16BE');
	if (mb_check_encoding($s, 'UTF-8')) return $s;
	return mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
}

/* Trozo de texto a partir de offset (en caracteres). */
function mcp_file_slice($text, $offset, &$meta) {
	$max = max(1000, (int)mcp_file_cfg('max_chars', 100000));
	$len = mb_strlen($text, 'UTF-8');
	$offset = max(0, min($offset, $len));
	$part = mb_substr($text, $offset, $max, 'UTF-8');
	// Que el trozo quepa en el resultado aunque tenga muchos caracteres multibyte.
	while (strlen($part) > mcp_file_budget() - 20000) $part = mb_substr($part, 0, (int)(mb_strlen($part, 'UTF-8') * 0.8), 'UTF-8');
	$meta['chars'] = $len;
	$meta['offset'] = $offset;
	$meta['returned_chars'] = mb_strlen($part, 'UTF-8');
	if ($offset + $meta['returned_chars'] < $len) $meta['next_offset'] = $offset + $meta['returned_chars'];
	return $part;
}

function mcp_file_xml_text($xml, $para_tags, $tab_tags = array(), $cell_tags = array()) {
	$xml = preg_replace('#<(w:tab|text:tab)\b[^>]*/>#', "\t", $xml);
	$xml = preg_replace('#<(w:br|text:line-break|a:br)\b[^>]*/>#', "\n", $xml);
	// El último párrafo de una celda no lleva salto: la celda termina en tabulador.
	foreach ($cell_tags as $c) foreach ($para_tags as $t) $xml = preg_replace('#</'.preg_quote($t, '#').'>\s*</'.preg_quote($c, '#').'>#', '</'.$c.'>', $xml);
	foreach ($cell_tags as $t) $xml = preg_replace('#</'.preg_quote($t, '#').'>#', "\t", $xml);
	foreach ($para_tags as $t) $xml = preg_replace('#</'.preg_quote($t, '#').'>#', "\n", $xml);
	$t = html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
	$t = preg_replace("/[ \t]+\n/", "\n", $t);
	return trim(preg_replace("/\n{3,}/", "\n\n", $t));
}

function mcp_file_zip_get($zip, $name) {
	$st = $zip->statName($name);
	if (!$st || $st['size'] > 50 * 1024 * 1024) return null;   // nada de bombas zip
	$s = $zip->getFromName($name);
	return $s === false ? null : $s;
}

function mcp_file_natsort_names($zip, $re) {
	$l = array();
	for ($i = 0; $i < $zip->numFiles; $i++) { $n = $zip->getNameIndex($i); if (preg_match($re, $n)) $l[] = $n; }
	natsort($l);
	return array_values($l);
}

/* Columna de una celda de Excel ("C7" → 2). */
function mcp_file_xlsx_col($ref) {
	if (!preg_match('/^([A-Z]+)/', $ref, $m)) return 0;
	$n = 0; foreach (str_split($m[1]) as $c) $n = $n * 26 + (ord($c) - 64);
	return $n - 1;
}

function mcp_file_xlsx_text($zip) {
	$shared = array();
	$ss = mcp_file_zip_get($zip, 'xl/sharedStrings.xml');
	if ($ss !== null && preg_match_all('#<si>(.*?)</si>#s', $ss, $m)) foreach ($m[1] as $si) $shared[] = html_entity_decode(strip_tags($si), ENT_QUOTES | ENT_XML1, 'UTF-8');
	$names = array();
	$wb = mcp_file_zip_get($zip, 'xl/workbook.xml');
	if ($wb !== null && preg_match_all('#<sheet\b[^>]*name="([^"]*)"#', $wb, $m)) $names = $m[1];
	$out = array();
	$maxrows = (int)mcp_file_cfg('sheet_max_rows', 5000);
	foreach (mcp_file_natsort_names($zip, '#^xl/worksheets/sheet\d+\.xml$#') as $i => $sheet) {
		$x = mcp_file_zip_get($zip, $sheet);
		if ($x === null) continue;
		$title = isset($names[$i]) ? html_entity_decode($names[$i], ENT_QUOTES | ENT_XML1, 'UTF-8') : 'Hoja '.($i + 1);
		$lines = array('## '.$title);
		preg_match_all('#<row\b[^>]*>(.*?)</row>#s', $x, $rows);
		foreach ($rows[1] as $ri => $r) {
			if ($ri >= $maxrows) { $lines[] = '(… más filas)'; break; }
			$cells = array();
			preg_match_all('#<c\b([^>]*?)(?:/>|>(.*?)</c>)#s', $r, $cs, PREG_SET_ORDER);
			foreach ($cs as $c) {
				$attr = $c[1]; $body = isset($c[2]) ? $c[2] : '';
				$ref = preg_match('/\br="([A-Z]+\d+)"/', $attr, $mm) ? $mm[1] : '';
				$type = preg_match('/\bt="([a-zA-Z]+)"/', $attr, $mm) ? $mm[1] : '';
				$v = preg_match('#<v>(.*?)</v>#s', $body, $mm) ? html_entity_decode($mm[1], ENT_QUOTES | ENT_XML1, 'UTF-8') : '';
				if ($type === 's') $v = isset($shared[(int)$v]) ? $shared[(int)$v] : '';
				elseif ($type === 'inlineStr') $v = html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_XML1, 'UTF-8');
				$col = $ref !== '' ? mcp_file_xlsx_col($ref) : count($cells);
				$cells[$col] = str_replace(array("\r", "\n", ';'), array('', ' ', ','), $v);
			}
			if (!$cells) continue;
			$row = array_fill(0, max(array_keys($cells)) + 1, '');
			foreach ($cells as $k => $v) $row[$k] = $v;
			$lines[] = rtrim(implode(';', $row), ';');
		}
		$out[] = implode("\n", $lines);
	}
	return implode("\n\n", $out);
}

function mcp_file_office_text($path, $name) {
	if (!class_exists('ZipArchive')) throw new McpToolError('Este servidor no tiene la extensión zip de PHP: no se puede leer este documento.');
	$zip = new ZipArchive();
	if ($zip->open($path) !== true) throw new McpToolError('El documento está dañado o no es un fichero de Office.');
	$ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
	$t = '';
	if ($ext === 'docx') {
		$parts = array('word/document.xml');
		foreach (mcp_file_natsort_names($zip, '#^word/(footnotes|endnotes)\.xml$#') as $n) $parts[] = $n;
		foreach ($parts as $p) { $x = mcp_file_zip_get($zip, $p); if ($x !== null) $t .= mcp_file_xml_text($x, array('w:p', 'w:tr'), array(), array('w:tc'))."\n\n"; }
	} elseif ($ext === 'pptx') {
		foreach (mcp_file_natsort_names($zip, '#^ppt/slides/slide\d+\.xml$#') as $i => $p) {
			$x = mcp_file_zip_get($zip, $p);
			if ($x !== null) $t .= '## Diapositiva '.($i + 1)."\n".mcp_file_xml_text($x, array('a:p'))."\n\n";
		}
	} elseif ($ext === 'xlsx') {
		$t = mcp_file_xlsx_text($zip);
	} else {
		$x = mcp_file_zip_get($zip, 'content.xml');
		if ($x !== null) $t = mcp_file_xml_text($x, array('text:p', 'text:h', 'table:table-row'), array(), array('table:table-cell'));
	}
	$zip->close();
	return trim($t);
}

/* -------------------------------------------------------------- imágenes */

/* Devuelve array(mime, bytes) que cabe en $budget bytes de base64, o null si no se puede. */
function mcp_file_image_fit($data, $mime, $budget) {
	$maxpx = (int)mcp_file_cfg('image_max_px', 1568);
	$info = @getimagesizefromstring($data);
	$w = $info ? (int)$info[0] : 0; $h = $info ? (int)$info[1] : 0;
	if (strlen($data) * 4 / 3 <= $budget && $w > 0 && max($w, $h) <= $maxpx) return array($mime, $data);
	if (!function_exists('imagecreatefromstring')) return null;
	$src = @imagecreatefromstring($data);
	if (!$src) return null;
	$w = imagesx($src); $h = imagesy($src);
	$side = min($maxpx, max($w, $h));
	foreach (array(85, 75, 65, 55) as $q) {
		for ($try = 0; $try < 4; $try++) {
			$sc = $side / max($w, $h);
			$nw = max(1, (int)round($w * $sc)); $nh = max(1, (int)round($h * $sc));
			$dst = imagecreatetruecolor($nw, $nh);
			imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));   // fondo blanco para las transparencias
			imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
			ob_start(); imagejpeg($dst, null, $q); $out = ob_get_clean();
			imagedestroy($dst);
			if (strlen($out) * 4 / 3 <= $budget) { imagedestroy($src); return array('image/jpeg', $out); }
			$side = (int)($side * 0.75);
			if ($side < 200) break;
		}
		$side = min($maxpx, max($w, $h));
	}
	imagedestroy($src);
	return null;
}

/* ------------------------------------------------------------------- PDF */

function mcp_file_bin($name) {
	$c = mcp_file_cfg('bin_'.$name, '');
	if ($c !== '' && is_executable($c)) return $c;
	foreach (array('/usr/bin/', '/usr/local/bin/', '/bin/') as $d) if (is_executable($d.$name)) return $d.$name;
	return null;
}

/* Ejecuta un programa sin shell, con tiempo máximo. Devuelve la salida estándar o null. */
function mcp_file_run($cmd, $max_out = 20000000) {
	if (!function_exists('proc_open')) return null;
	$to = mcp_file_bin('timeout');
	if ($to) $cmd = array_merge(array($to, (string)(int)mcp_file_cfg('tool_timeout', 20)), $cmd);
	if (PHP_VERSION_ID < 70400) $cmd = implode(' ', array_map('escapeshellarg', $cmd));
	$p = @proc_open($cmd, array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes);
	if (!is_resource($p)) return null;
	$out = '';
	while (!feof($pipes[1])) { $out .= fread($pipes[1], 65536); if (strlen($out) > $max_out) break; }
	fclose($pipes[1]);
	$code = proc_close($p);
	return $code === 0 ? $out : null;
}

function mcp_file_pdf_pages($path) {
	$bin = mcp_file_bin('pdfinfo');
	if (!$bin) return null;
	$o = mcp_file_run(array($bin, $path), 100000);
	return $o !== null && preg_match('/^Pages:\s+(\d+)/m', $o, $m) ? (int)$m[1] : null;
}

/* "2", "1-3" o "1,4" → lista de páginas (como mucho pdf_max_pages). */
function mcp_file_parse_pages($s, $total) {
	$max = (int)mcp_file_cfg('pdf_max_pages', 5);
	$l = array();
	foreach (explode(',', (string)$s) as $part) {
		$part = trim($part);
		if (preg_match('/^(\d+)-(\d+)$/', $part, $m)) { for ($i = (int)$m[1]; $i <= (int)$m[2] && count($l) < 50; $i++) $l[] = $i; }
		elseif (ctype_digit($part)) $l[] = (int)$part;
		elseif ($part !== '') throw new McpToolError('pages no válido: usa por ejemplo "2", "1-3" o "1,4".');
	}
	$l = array_values(array_unique(array_filter($l, function ($p) use ($total) { return $p >= 1 && ($total === null || $p <= $total); })));
	if (!$l) throw new McpToolError('Esas páginas no existen en el PDF'.($total ? ' (tiene '.$total.')' : '').'.');
	return array_slice($l, 0, $max);
}

function mcp_file_pdf_images($path, $pages, &$meta, $budget) {
	$bin = mcp_file_bin('pdftoppm');
	if (!$bin) return null;
	$blocks = array();
	$per = (int)($budget / max(1, count($pages)));
	$dpi = (string)(int)mcp_file_cfg('pdf_dpi', 110);
	foreach ($pages as $pg) {
		$png = mcp_file_run(array($bin, '-r', $dpi, '-f', (string)$pg, '-l', (string)$pg, '-png', '-singlefile', $path));   // sin raíz de salida: PNG por la salida estándar
		if ($png === null || $png === '') continue;
		$img = mcp_file_image_fit($png, 'image/png', $per);
		if (!$img) continue;
		$blocks[] = array('type' => 'image', 'data' => base64_encode($img[1]), 'mimeType' => $img[0]);
		$meta['page_images'][] = $pg;
	}
	return $blocks;
}

/* ----------------------------------------------------------- herramienta */

function mcp_file_result($f, $args) {
	$path = (string)$f['path'];
	$root = realpath(MCP_DOCROOT.'/files');
	$real = realpath($path);
	// Segunda comprobación, aquí en el front: la ruta tiene que seguir dentro de files/.
	if ($root === false || $real === false || strpos($real, $root.DIRECTORY_SEPARATOR) !== 0 || !is_file($real)) throw new McpToolError('El fichero no está en el servidor.');
	$size = filesize($real);
	$name = (string)$f['name'];
	$mime = mcp_file_mime($real, $name);
	$kind = mcp_file_kind($mime, $name);
	$meta = array('name' => $name, 'mime' => $mime, 'size' => $size, 'field' => $f['field'], 'file' => $f['file'], 'files_in_field' => $f['files']);
	$maxb = (int)mcp_file_cfg('max_bytes', 25 * 1024 * 1024);
	if ($size > $maxb) throw new McpToolError('El fichero ocupa '.round($size / 1048576, 1).' MB y el máximo por MCP es '.round($maxb / 1048576).' MB. Descárgalo desde la web de RAD.');
	$offset = isset($args['offset']) ? max(0, (int)$args['offset']) : 0;
	$pages = isset($args['pages']) ? (string)$args['pages'] : '';
	$blocks = array();

	if ($kind === 'image') {
		$img = mcp_file_image_fit(file_get_contents($real), $mime, mcp_file_budget() - 5000);
		if (!$img) throw new McpToolError('No se ha podido preparar la imagen (formato no admitido o demasiado grande).');
		if ($img[0] !== $mime || strlen($img[1]) !== $size) $meta['resized'] = true;
		$meta['returned'] = 'image';
		$blocks[] = array('type' => 'image', 'data' => base64_encode($img[1]), 'mimeType' => $img[0]);
	} elseif ($kind === 'text') {
		$t = mcp_file_to_utf8(file_get_contents($real));
		if (preg_match('/\.html?$/i', $name)) { $t = preg_replace('#<(script|style)\b.*?</\1>#is', '', $t); $t = trim(html_entity_decode(strip_tags($t), ENT_QUOTES, 'UTF-8')); }
		$meta['returned'] = 'text';
		$blocks[] = array('type' => 'text', 'text' => mcp_file_slice($t, $offset, $meta));
	} elseif ($kind === 'office') {
		$t = mcp_file_office_text($real, $name);
		$meta['returned'] = 'text';
		$meta['note'] = 'Texto extraído del documento (sin formato ni imágenes).';
		$blocks[] = array('type' => 'text', 'text' => $t !== '' ? mcp_file_slice($t, $offset, $meta) : '(El documento no tiene texto.)');
	} elseif ($kind === 'pdf') {
		$total = mcp_file_pdf_pages($real);
		if ($total !== null) $meta['pages'] = $total;
		$text = '';
		if ($pages === '') {
			$bin = mcp_file_bin('pdftotext');
			if (!$bin) throw new McpToolError('Para leer PDF, el servidor de RAD necesita poppler-utils (pdftotext y pdftoppm). Pídeselo al administrador o descárgalo desde la web.');
			$text = (string)mcp_file_run(array($bin, '-layout', '-enc', 'UTF-8', $real, '-'));
			$text = trim(str_replace("\f", "\n\n", mcp_file_to_utf8($text)));
		}
		// Sin texto (escaneado) o páginas pedidas: imágenes de las páginas.
		$letters = preg_match_all('/\pL/u', $text);
		if ($pages !== '' || $letters < 30 * max(1, min((int)$total, 3))) {
			$want = mcp_file_parse_pages($pages !== '' ? $pages : '1-'.(int)mcp_file_cfg('pdf_max_pages', 5), $total);
			$imgs = mcp_file_pdf_images($real, $want, $meta, mcp_file_budget() - 20000 - min(strlen($text), 200000));
			if ($imgs === null && $text === '') throw new McpToolError('Este PDF no tiene texto y el servidor no tiene pdftoppm (poppler-utils) para convertir las páginas en imágenes.');
			if ($imgs) { $blocks = array_merge($blocks, $imgs); $meta['returned'] = 'page_images'; }
			if ($total !== null && $want && end($want) < $total) $meta['more_pages'] = 'Pide otras páginas con pages, p. ej. "'.(end($want) + 1).'-'.min($total, end($want) + count($want)).'".';
		}
		if ($text !== '') {
			array_unshift($blocks, array('type' => 'text', 'text' => mcp_file_slice($text, $offset, $meta)));
			$meta['returned'] = isset($meta['page_images']) ? 'text+page_images' : 'text';
		}
		if (!$blocks) throw new McpToolError('No se ha podido leer el PDF.');
	} else {
		throw new McpToolError('Claude no puede leer este tipo de fichero ('.$mime.', '.$name.'). Formatos admitidos: imágenes, PDF, texto, CSV, Word, Excel, PowerPoint y OpenDocument.');
	}
	array_unshift($blocks, array('type' => 'text', 'text' => mcp_json($meta, true)));
	return array('content' => $blocks, 'data' => $meta);
}

/* ------------------------------------------------------------ subida (put_file) */

/* Nombre que da Claude: solo el nombre (sin carpetas), 1-120 caracteres. El ejecutor le aplica además
 * la versión estricta de RAD_nameSecure (.txt a lo ejecutable) y RAD_nameDownload. */
function mcp_file_upload_name($n) {
	if (!is_string($n)) throw new McpToolError('Falta el argumento name (nombre del fichero, p. ej. informe.pdf).');
	$n = trim($n);
	if ($n === '' || mb_strlen($n, 'UTF-8') > 120 || preg_match('#[/\\\\\x00-\x1f\x7f]#', $n) || $n[0] === '.' || $n === '..')
		throw new McpToolError('name no válido: solo el nombre del fichero (sin carpetas, sin empezar por punto, máximo 120 caracteres).');
	return $n;
}

/* Guarda el contenido en un temporal radmcp-up-* que lee el ejecutor. Devuelve array(ruta, bytes, origen). */
function mcp_file_upload_tmp($args) {
	$max = (int)mcp_file_cfg('upload_max_bytes', 10485760);
	$src = array();
	foreach (array('text', 'base64', 'url') as $k) if (isset($args[$k])) $src[] = $k;
	if (count($src) !== 1) throw new McpToolError('Indica el contenido con uno solo de: text (texto), base64 o url.');
	$k = $src[0];
	if (!is_string($args[$k])) throw new McpToolError('Argumento no válido: '.$k.'.');
	$tmp = tempnam(sys_get_temp_dir(), 'radmcp-up-');
	if ($tmp === false) throw new McpToolError('No se ha podido preparar el fichero en el servidor.');
	@chmod($tmp, 0600);
	try {
		if ($k === 'text') {
			$data = $args['text'];
			if (!mb_check_encoding($data, 'UTF-8')) throw new McpToolError('text tiene que ser UTF-8.');
		} elseif ($k === 'base64') {
			$b = preg_replace('/\s+/', '', $args['base64']);
			if (preg_match('#^data:[^,]{0,100},#', $b)) $b = substr($b, strpos($b, ',') + 1);   // data:...;base64,
			$data = base64_decode($b, true);
			if ($data === false) throw new McpToolError('base64 no válido.');
		} else {
			if (!mcp_file_cfg('upload_url', true)) throw new McpToolError('La descarga de ficheros desde una URL está desactivada en este RAD; usa text o base64.');
			mcp_file_fetch_url($args['url'], $tmp, $max);
			$data = null;
		}
		if ($data !== null) {
			if ($data === '') throw new McpToolError('El fichero está vacío.');
			if (strlen($data) > $max) throw new McpToolError('El fichero ocupa '.round(strlen($data) / 1048576, 1).' MB y el máximo por MCP es '.round($max / 1048576, 1).' MB.');
			if (file_put_contents($tmp, $data) !== strlen($data)) throw new McpToolError('No se ha podido preparar el fichero en el servidor.');
		}
		clearstatcache(true, $tmp);
		$size = (int)filesize($tmp);
		if ($size <= 0) throw new McpToolError('El fichero está vacío.');
		@chmod($tmp, 0644);   // el ejecutor corre con el mismo usuario, pero por si acaso
		return array($tmp, $size, $k);
	} catch (Exception $e) { @unlink($tmp); throw $e; }
}

/* Una IP a la que se puede conectar: pública (ni privada, ni reservada, ni loopback, ni CGNAT 100.64/10). */
function mcp_file_public_ip($ip) {
	if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return false;
	$l = ip2long($ip);
	foreach (array(array('100.64.0.0', 10), array('0.0.0.0', 8), array('192.0.0.0', 24), array('198.18.0.0', 15), array('224.0.0.0', 3)) as $n) {
		if ((($l ^ ip2long($n[0])) >> (32 - $n[1])) === 0) return false;
	}
	return true;
}

/* Descarga https a $dest con la IP fijada (sin rebinding de DNS), sin redirecciones automáticas
 * (hasta 3, validando cada una), con tope de tamaño y de tiempo. Solo IPv4 pública y puerto 443. */
function mcp_file_fetch_url($url, $dest, $max) {
	if (!function_exists('curl_init')) throw new McpToolError('Este servidor no tiene la extensión curl de PHP: usa text o base64.');
	$deadline = time() + max(5, (int)mcp_file_cfg('url_timeout', 30));
	for ($hop = 0; $hop <= 3; $hop++) {
		$p = parse_url($url);
		if (!is_array($p) || strtolower(isset($p['scheme']) ? $p['scheme'] : '') !== 'https' || empty($p['host']) || isset($p['user']) || isset($p['pass'])
			|| (isset($p['port']) && (int)$p['port'] !== 443) || strlen($url) > 2000)
			throw new McpToolError('url no válida: solo direcciones https:// públicas (puerto 443, sin usuario ni contraseña).');
		$host = strtolower(trim($p['host'], '[]'));
		if (filter_var($host, FILTER_VALIDATE_IP)) $ips = array($host);
		else {
			if (!preg_match('/^[a-z0-9.-]+$/', $host) || preg_match('/(^|\.)(localhost|local|internal|lan|home|arpa)$/', $host)) throw new McpToolError('url no válida: el servidor no es público.');
			$ips = @gethostbynamel($host);
			if (!$ips) throw new McpToolError('No se encuentra el servidor de la url.');
		}
		foreach ($ips as $ip) if (!mcp_file_public_ip($ip)) throw new McpToolError('url no válida: apunta a una red interna o reservada.');
		$ip = $ips[0];
		$fh = fopen($dest, 'wb');
		if (!$fh) throw new McpToolError('No se ha podido preparar el fichero en el servidor.');
		$got = 0; $big = false;
		$ch = curl_init();
		curl_setopt_array($ch, array(
			CURLOPT_URL => $url,
			CURLOPT_RESOLVE => array($host.':443:'.$ip),
			CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
			CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
			CURLOPT_FOLLOWLOCATION => false, CURLOPT_NOPROXY => '*', CURLOPT_PROXY => '',
			CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
			CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => max(1, $deadline - time()),
			CURLOPT_USERAGENT => 'RAD-MCP/'.MCP_VERSION, CURLOPT_HTTPHEADER => array('Accept: */*'),
			CURLOPT_HEADER => false,
			CURLOPT_WRITEFUNCTION => function ($c, $chunk) use ($fh, &$got, &$big, $max) {
				$got += strlen($chunk);
				if ($got > $max) { $big = true; return 0; }
				return fwrite($fh, $chunk);
			},
		));
		$ok = curl_exec($ch);
		$code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		$loc = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
		curl_close($ch);
		fclose($fh);
		if ($big) throw new McpToolError('El fichero de la url pasa del máximo por MCP ('.round($max / 1048576, 1).' MB).');
		if ($code >= 300 && $code < 400 && $loc !== '') { $url = $loc; continue; }
		if ($ok === false || $code === 0) throw new McpToolError('No se ha podido descargar la url (conexión o certificado).');
		if ($code !== 200) throw new McpToolError('La url respondió con el código HTTP '.$code.'.');
		return;
	}
	throw new McpToolError('La url redirige demasiadas veces.');
}
