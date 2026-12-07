<?php
/**
 * UmlService
 *
 * Generates Mermaid Class, Sequence, and Package diagrams purely from
 * indexed MySQL tables (code_symbols, code_calls, symbol_edges, dependency_edges, project_files).
 * Never parses source files or sends source code.
 */

class UmlService
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::connect();
    }

    public function getOptions(int $projectId, string $search = ''): array
    {
        $proj = $this->requireParsedProject($projectId);

        $like = '%' . $search . '%';
        $hasSearch = $search !== '';

        // Classes / Types
        $sqlCls = "SELECT cs.id, cs.name, cs.qualified_name, cs.kind, cs.file_id, cs.start_line, cs.end_line, pf.path AS file_path
                   FROM code_symbols cs
                   JOIN project_files pf ON pf.id = cs.file_id
                   WHERE cs.project_id = ? AND cs.kind IN ('class','interface','trait','enum')";
        $paramsCls = [$projectId];
        if ($hasSearch) {
            $sqlCls .= " AND (cs.name LIKE ? OR cs.qualified_name LIKE ? OR pf.path LIKE ?)";
            array_push($paramsCls, $like, $like, $like);
        }
        $sqlCls .= " ORDER BY cs.name ASC LIMIT 200";
        $stmtCls = $this->db->prepare($sqlCls);
        $stmtCls->execute($paramsCls);
        $classes = $stmtCls->fetchAll() ?: [];

        // Folders & Files
        $stmtF = $this->db->prepare("SELECT id, path, language, `lines` FROM project_files WHERE project_id = ? ORDER BY path ASC");
        $stmtF->execute([$projectId]);
        $foldersMap = [];
        $filesList = [];
        while ($r = $stmtF->fetch()) {
            $dir = $this->normalizeFolder($r['path']);
            $foldersMap[$dir] = ($foldersMap[$dir] ?? 0) + 1;
            if (count($filesList) < 200) {
                $filesList[] = [
                    'id'       => (int)$r['id'],
                    'path'     => $r['path'],
                    'name'     => basename(str_replace('\\', '/', $r['path'])),
                    'folder'   => $dir,
                    'language' => $r['language'] ?? 'Unknown',
                    'lines'    => (int)$r['lines'],
                ];
            }
        }
        $folders = [];
        foreach ($foldersMap as $f => $cnt) {
            if ($hasSearch && stripos($f, $search) === false) continue;
            $folders[] = ['path' => $f, 'file_count' => $cnt];
        }

        // Entry functions / methods for Sequence diagram
        $sqlFn = "SELECT cs.id, cs.name, cs.qualified_name, cs.kind, cs.file_id, cs.start_line, pf.path AS file_path
                  FROM code_symbols cs
                  JOIN project_files pf ON pf.id = cs.file_id
                  WHERE cs.project_id = ? AND cs.kind IN ('function','method','constructor')";
        $paramsFn = [$projectId];
        if ($hasSearch) {
            $sqlFn .= " AND (cs.name LIKE ? OR cs.qualified_name LIKE ? OR pf.path LIKE ?)";
            array_push($paramsFn, $like, $like, $like);
        }
        $sqlFn .= " ORDER BY cs.name ASC LIMIT 120";
        $stmtFn = $this->db->prepare($sqlFn);
        $stmtFn->execute($paramsFn);
        $functions = $stmtFn->fetchAll() ?: [];

        return [
            'parse_status'    => $proj['parse_status'],
            'graph_status'    => $proj['graph_status'] ?? 'not_started',
            'classes'         => $classes,
            'folders'         => $folders,
            'files'           => $filesList,
            'entry_functions' => $functions,
        ];
    }

    public function getDiagram(int $projectId, array $params): array
    {
        $proj = $this->requireParsedProject($projectId);
        $type = $params['type'] ?? 'class';

        return match ($type) {
            'sequence' => $this->buildSequenceDiagram($projectId, $params),
            'package'  => $this->buildPackageDiagram($projectId, $proj, $params),
            default    => $this->buildClassDiagram($projectId, $params),
        };
    }

    private function buildClassDiagram(int $projectId, array $params): array
    {
        $folder       = isset($params['folder']) && $params['folder'] !== '' ? trim((string)$params['folder']) : null;
        $focusClassId = isset($params['focus_class_id']) ? (int)$params['focus_class_id'] : 0;
        $depth        = max(1, min(2, (int)($params['depth'] ?? 1)));
        $showMembers  = isset($params['show_members']) ? (bool)$params['show_members'] : true;

        $stmtAll = $this->db->prepare(
            "SELECT cs.*, pf.path AS file_path
             FROM code_symbols cs
             JOIN project_files pf ON pf.id = cs.file_id
             WHERE cs.project_id = ? AND cs.kind IN ('class','interface','trait','enum')
             ORDER BY cs.name ASC"
        );
        $stmtAll->execute([$projectId]);
        $allClasses = $stmtAll->fetchAll() ?: [];

        if (empty($allClasses)) {
            return [
                'type'         => 'class',
                'mermaid'      => '',
                'empty_reason' => 'no_classes',
                'counts'       => ['classes' => 0, 'members' => 0, 'relations' => 0],
                'truncated'    => false,
            ];
        }

        $byId = [];
        $byName = [];
        foreach ($allClasses as $c) {
            $id = (int)$c['id'];
            $c['_folder'] = $this->normalizeFolder($c['file_path']);
            $byId[$id] = $c;
            $byName[strtolower($c['name'])][] = $id;
        }

        // Load symbol_edges for relations & focus BFS
        $stmtEdges = $this->db->prepare("SELECT source_symbol_id, target_symbol_id, edge_type FROM symbol_edges WHERE project_id = ?");
        $stmtEdges->execute([$projectId]);
        $symEdges = $stmtEdges->fetchAll() ?: [];

        $selectedIds = [];
        if ($focusClassId > 0) {
            if (!isset($byId[$focusClassId])) {
                throw new RuntimeException("Class #{$focusClassId} not found in project #{$projectId}.");
            }
            $selectedIds[$focusClassId] = true;
            $frontier = [$focusClassId];
            for ($d = 0; $d < $depth; $d++) {
                $next = [];
                foreach ($frontier as $curr) {
                    foreach ($symEdges as $se) {
                        $s = (int)$se['source_symbol_id'];
                        $t = (int)$se['target_symbol_id'];
                        if ($s === $curr && isset($byId[$t]) && !isset($selectedIds[$t])) {
                            $selectedIds[$t] = true;
                            $next[] = $t;
                        }
                        if ($t === $curr && isset($byId[$s]) && !isset($selectedIds[$s])) {
                            $selectedIds[$s] = true;
                            $next[] = $s;
                        }
                    }
                    // Also check extends_name
                    $extName = strtolower((string)($byId[$curr]['extends_name'] ?? ''));
                    if ($extName && isset($byName[$extName])) {
                        foreach ($byName[$extName] as $tid) {
                            if (!isset($selectedIds[$tid])) {
                                $selectedIds[$tid] = true;
                                $next[] = $tid;
                            }
                        }
                    }
                }
                $frontier = $next;
            }
        } elseif ($folder !== null) {
            foreach ($byId as $id => $c) {
                if ($c['_folder'] === $folder) {
                    $selectedIds[$id] = true;
                }
            }
        } else {
            foreach ($byId as $id => $_) {
                $selectedIds[$id] = true;
            }
        }

        $totalMatched = count($selectedIds);
        $truncated = $totalMatched > 30;
        $keptIds = array_slice(array_keys($selectedIds), 0, 30);
        $keptSet = array_flip($keptIds);

        if (empty($keptIds)) {
            return [
                'type'         => 'class',
                'mermaid'      => '',
                'empty_reason' => 'no_classes',
                'counts'       => ['classes' => 0, 'members' => 0, 'relations' => 0],
                'truncated'    => false,
            ];
        }

        // Fetch members (max 15 per class)
        $membersByClass = [];
        $totalMembers = 0;
        if ($showMembers) {
            $placeholders = implode(',', array_fill(0, count($keptIds), '?'));
            $stmtMem = $this->db->prepare(
                "SELECT * FROM code_symbols
                 WHERE project_id = ? AND parent_id IN ({$placeholders})
                   AND kind IN ('property','method','constructor','constant')
                 ORDER BY FIELD(kind,'property','constant','constructor','method'), start_line ASC"
            );
            $stmtMem->execute(array_merge([$projectId], $keptIds));
            while ($m = $stmtMem->fetch()) {
                $pid = (int)$m['parent_id'];
                if (!isset($membersByClass[$pid])) $membersByClass[$pid] = [];
                if (count($membersByClass[$pid]) < 15) {
                    $membersByClass[$pid][] = $m;
                    $totalMembers++;
                } else {
                    $truncated = true;
                }
            }
        }

        $lines = ['classDiagram'];
        $relations = [];
        $seenRel = [];

        foreach ($keptIds as $cid) {
            $c = $byId[$cid];
            $nodeId = 'C_' . $cid;
            $label = $this->sanitizeLabel($c['name']);
            $lines[] = "  class {$nodeId}[\"{$label}\"] {";
            if ($c['kind'] !== 'class') {
                $lines[] = "    <<{$this->sanitizeLabel($c['kind'])}>>";
            }
            if ($showMembers && !empty($membersByClass[$cid])) {
                foreach ($membersByClass[$cid] as $m) {
                    $vis = match ($m['visibility'] ?? 'none') {
                        'public'    => '+',
                        'private'   => '-',
                        'protected' => '#',
                        default     => '~',
                    };
                    $mName = $this->sanitizeLabel($m['name']);
                    if ($m['kind'] === 'property' || $m['kind'] === 'constant') {
                        $t = !empty($m['return_type']) ? ' ' . $this->sanitizeLabel($m['return_type']) : '';
                        $lines[] = "    {$vis}{$mName}{$t}";
                        $this->tryAddTypeAssociation($cid, (string)($m['return_type'] ?? ''), $byName, $keptSet, $relations, $seenRel);
                    } else {
                        $params = !empty($m['params_json']) ? json_decode($m['params_json'], true) : [];
                        $pParts = [];
                        if (is_array($params)) {
                            foreach ($params as $p) {
                                if (is_array($p)) {
                                    $pn = $this->sanitizeLabel((string)($p['name'] ?? 'arg'));
                                    $pt = !empty($p['type']) ? $this->sanitizeLabel((string)$p['type']) : '';
                                    $pParts[] = $pt ? "{$pt} {$pn}" : $pn;
                                    $this->tryAddTypeAssociation($cid, (string)($p['type'] ?? ''), $byName, $keptSet, $relations, $seenRel);
                                } elseif (is_string($p)) {
                                    $pParts[] = $this->sanitizeLabel($p);
                                }
                            }
                        }
                        $ret = !empty($m['return_type']) ? ' ' . $this->sanitizeLabel($m['return_type']) : '';
                        $lines[] = "    {$vis}{$mName}(" . implode(', ', $pParts) . "){$ret}";
                    }
                }
            }
            $lines[] = "  }";

            // Extends
            $ext = strtolower(trim((string)($c['extends_name'] ?? '')));
            if ($ext !== '' && isset($byName[$ext])) {
                foreach ($byName[$ext] as $tid) {
                    if ($tid !== $cid && isset($keptSet[$tid])) {
                        $k = "{$tid}<|--{$cid}";
                        if (!isset($seenRel[$k])) {
                            $seenRel[$k] = true;
                            $relations[] = "  C_{$tid} <|-- {$nodeId}";
                        }
                    }
                }
            }

            // Implements
            $impls = !empty($c['implements_json']) ? json_decode($c['implements_json'], true) : [];
            if (is_array($impls)) {
                foreach ($impls as $impName) {
                    $low = strtolower(trim((string)$impName));
                    if ($low !== '' && isset($byName[$low])) {
                        foreach ($byName[$low] as $tid) {
                            if ($tid !== $cid && isset($keptSet[$tid])) {
                                $k = "{$tid}<|..{$cid}";
                                if (!isset($seenRel[$k])) {
                                    $seenRel[$k] = true;
                                    $relations[] = "  C_{$tid} <|.. {$nodeId}";
                                }
                            }
                        }
                    }
                }
            }
        }

        // Symbol edges (extends, implements, uses_trait)
        foreach ($symEdges as $se) {
            $s = (int)$se['source_symbol_id'];
            $t = (int)$se['target_symbol_id'];
            if (!isset($keptSet[$s], $keptSet[$t]) || $s === $t) continue;
            $et = $se['edge_type'];
            if ($et === 'extends') {
                $k = "{$t}<|--{$s}";
                if (!isset($seenRel[$k])) { $seenRel[$k] = true; $relations[] = "  C_{$t} <|-- C_{$s}"; }
            } elseif ($et === 'implements' || $et === 'uses_trait') {
                $k = "{$t}<|..{$s}";
                if (!isset($seenRel[$k])) { $seenRel[$k] = true; $relations[] = "  C_{$t} <|.. C_{$s}"; }
            }
        }

        $mermaid = implode("\n", array_merge($lines, $relations));

        return [
            'type'         => 'class',
            'mermaid'      => $mermaid,
            'empty_reason' => null,
            'counts'       => ['classes' => count($keptIds), 'members' => $totalMembers, 'relations' => count($relations)],
            'truncated'    => $truncated,
        ];
    }

    private function tryAddTypeAssociation(int $srcId, string $typeStr, array $byName, array $keptSet, array &$relations, array &$seenRel): void
    {
        $clean = preg_replace('/[^a-zA-Z0-9_]/', ' ', $typeStr);
        foreach (explode(' ', trim($clean)) as $tok) {
            $low = strtolower($tok);
            if ($low !== '' && isset($byName[$low])) {
                foreach ($byName[$low] as $tid) {
                    if ($tid !== $srcId && isset($keptSet[$tid])) {
                        $k = "{$srcId}-->{$tid}";
                        if (!isset($seenRel[$k])) {
                            $seenRel[$k] = true;
                            $relations[] = "  C_{$srcId} --> C_{$tid} : uses";
                        }
                    }
                }
            }
        }
    }

    private function buildSequenceDiagram(int $projectId, array $params): array
    {
        $entryId = (int)($params['entry_symbol_id'] ?? 0);
        $maxDepth = max(1, min(4, (int)($params['depth'] ?? 3)));

        if ($entryId <= 0) {
            return [
                'type'         => 'sequence',
                'mermaid'      => '',
                'empty_reason' => 'no_entry',
                'counts'       => ['participants' => 0, 'messages' => 0],
                'truncated'    => false,
                'note'         => 'Static approximation: loops and conditions are not shown',
            ];
        }

        $stmtEntry = $this->db->prepare(
            "SELECT cs.id, cs.name, cs.qualified_name, cs.file_id, pf.path AS file_path
             FROM code_symbols cs JOIN project_files pf ON pf.id = cs.file_id
             WHERE cs.id = ? AND cs.project_id = ?"
        );
        $stmtEntry->execute([$entryId, $projectId]);
        $entry = $stmtEntry->fetch();
        if (!$entry) {
            throw new RuntimeException("Entry symbol #{$entryId} not found in project #{$projectId}.");
        }

        // Load all project symbols & resolved edges for strict target resolution (never guess unresolved calls)
        $stmtSyms = $this->db->prepare("SELECT id, file_id, name, qualified_name FROM code_symbols WHERE project_id = ? AND kind IN ('function','method','constructor')");
        $stmtSyms->execute([$projectId]);
        $symsById = [];
        $symsByFileAndName = [];
        foreach ($stmtSyms->fetchAll() ?: [] as $s) {
            $sid = (int)$s['id'];
            $symsById[$sid] = $s;
            $symsByFileAndName[(int)$s['file_id'] . ':' . strtolower($s['name'])] = $sid;
        }

        // File dependencies from dependency_edges
        $stmtDep = $this->db->prepare("SELECT source_file_id, target_file_id FROM dependency_edges WHERE project_id = ? AND is_resolved = 1 AND target_file_id IS NOT NULL");
        $stmtDep->execute([$projectId]);
        $depTargetsByFile = [];
        foreach ($stmtDep->fetchAll() ?: [] as $d) {
            $depTargetsByFile[(int)$d['source_file_id']][] = (int)$d['target_file_id'];
        }

        // Symbol edges (calls)
        $stmtSE = $this->db->prepare("SELECT source_symbol_id, target_symbol_id FROM symbol_edges WHERE project_id = ? AND edge_type = 'calls'");
        $stmtSE->execute([$projectId]);
        $symCallTargets = [];
        foreach ($stmtSE->fetchAll() ?: [] as $se) {
            $symCallTargets[(int)$se['source_symbol_id']][] = (int)$se['target_symbol_id'];
        }

        // All code_calls ordered by line
        $stmtCalls = $this->db->prepare("SELECT caller_symbol_id, callee_name, file_id, line FROM code_calls WHERE project_id = ? AND caller_symbol_id IS NOT NULL ORDER BY line ASC");
        $stmtCalls->execute([$projectId]);
        $callsByCaller = [];
        foreach ($stmtCalls->fetchAll() ?: [] as $c) {
            $callsByCaller[(int)$c['caller_symbol_id']][] = $c;
        }

        $participants = [$entryId => $entry['name']];
        $messages = [];
        $truncated = false;

        $walk = function (int $callerId, int $curDepth, array $stack) use (&$walk, &$participants, &$messages, &$truncated, $maxDepth, $symsById, $symsByFileAndName, $depTargetsByFile, $callsByCaller): void {
            if ($curDepth > $maxDepth || count($messages) >= 40) {
                if (count($messages) >= 40) $truncated = true;
                return;
            }
            $calls = $callsByCaller[$callerId] ?? [];
            foreach ($calls as $call) {
                if (count($messages) >= 40) {
                    $truncated = true;
                    return;
                }
                $calleeLow = strtolower((string)$call['callee_name']);
                $srcFileId = (int)$call['file_id'];

                // Resolve conservatively: same file first, then resolved dependency_edges files
                $targetId = $symsByFileAndName[$srcFileId . ':' . $calleeLow] ?? null;
                if (!$targetId && !empty($depTargetsByFile[$srcFileId])) {
                    $matches = [];
                    foreach ($depTargetsByFile[$srcFileId] as $tfid) {
                        if (isset($symsByFileAndName[$tfid . ':' . $calleeLow])) {
                            $matches[] = $symsByFileAndName[$tfid . ':' . $calleeLow];
                        }
                    }
                    if (count($matches) === 1) {
                        $targetId = $matches[0];
                    }
                }
                if (!$targetId || !isset($symsById[$targetId])) {
                    continue; // Never guess unresolved calls
                }

                $participants[$targetId] = $symsById[$targetId]['name'];
                $fromP = 'P_' . $callerId;
                $toP   = 'P_' . $targetId;
                $lbl   = $this->sanitizeLabel($symsById[$targetId]['name'] . '() [L' . (int)$call['line'] . ']');

                if (in_array($targetId, $stack, true)) {
                    $messages[] = "  {$fromP}->>{$toP}: {$lbl} (recursion)";
                    continue;
                }

                $messages[] = "  {$fromP}->>+{$toP}: {$lbl}";
                $walk($targetId, $curDepth + 1, array_merge($stack, [$targetId]));
                if (count($messages) < 40) {
                    $messages[] = "  {$toP}-->>-{$fromP}: return";
                }
            }
        };

        $walk($entryId, 1, [$entryId]);

        if (empty($messages)) {
            return [
                'type'         => 'sequence',
                'mermaid'      => '',
                'empty_reason' => 'no_calls',
                'counts'       => ['participants' => 1, 'messages' => 0],
                'truncated'    => false,
                'note'         => 'Static approximation: loops and conditions are not shown',
            ];
        }

        $lines = ['sequenceDiagram'];
        foreach ($participants as $pid => $pname) {
            $lines[] = '  participant P_' . $pid . ' as ' . $this->sanitizeLabel($pname);
        }
        $mermaid = implode("\n", array_merge($lines, $messages));

        return [
            'type'         => 'sequence',
            'mermaid'      => $mermaid,
            'empty_reason' => null,
            'counts'       => ['participants' => count($participants), 'messages' => count($messages)],
            'truncated'    => $truncated,
            'note'         => 'Static approximation: loops and conditions are not shown',
        ];
    }

    private function buildPackageDiagram(int $projectId, array $proj, array $params = []): array
    {
        $showFilesFolder = trim((string)($params['show_files_folder'] ?? ''));

        $stmtFiles = $this->db->prepare("SELECT id, path FROM project_files WHERE project_id = ? ORDER BY path ASC");
        $stmtFiles->execute([$projectId]);
        $allFiles = $stmtFiles->fetchAll() ?: [];

        if (empty($allFiles)) {
            return [
                'type'            => 'package',
                'mermaid'         => '',
                'empty_reason'    => 'no_files',
                'graph_built'     => ($proj['graph_status'] ?? 'not_started') === 'done',
                'over_40_files'   => false,
                'no_links_reason' => null,
                'counts'          => ['packages' => 0, 'edges' => 0],
                'truncated'       => false,
            ];
        }

        $totalFiles = count($allFiles);
        $over40 = $totalFiles > 40;
        $fileFolder = [];
        $filesByFolder = [];
        $pathToFileId = [];

        foreach ($allFiles as $f) {
            $fid = (int)$f['id'];
            $normPath = ltrim(str_replace('\\', '/', $f['path']), '/');
            $dir = $this->normalizeFolder($normPath);
            $fileFolder[$fid] = $dir;
            $filesByFolder[$dir][] = ['id' => $fid, 'name' => basename($normPath), 'path' => $normPath];
            $pathToFileId[strtolower($normPath)] = $fid;
        }

        $folders = array_keys($filesByFolder);
        sort($folders);
        $truncated = count($folders) > 40;
        $folders = array_slice($folders, 0, 40);
        $folderId = [];
        foreach ($folders as $idx => $f) {
            $folderId[$f] = 'PKG_' . $idx;
        }

        // Collect dependency_edges (including HTML/CSS 'include')
        $stmtEdges = $this->db->prepare(
            "SELECT source_file_id, target_file_id, edge_type, weight
             FROM dependency_edges
             WHERE project_id = ? AND is_resolved = 1 AND target_file_id IS NOT NULL"
        );
        $stmtEdges->execute([$projectId]);
        $fileEdges = [];
        foreach ($stmtEdges->fetchAll() ?: [] as $e) {
            $sf = (int)$e['source_file_id'];
            $tf = (int)$e['target_file_id'];
            if ($sf !== $tf && isset($fileFolder[$sf], $fileFolder[$tf])) {
                $fileEdges[] = ['src' => $sf, 'tgt' => $tf, 'dashed' => false, 'label' => ''];
            }
        }

        // Also check api_consumers for /.netlify/functions/NAME
        try {
            $stmtCons = $this->db->prepare("SELECT file_id, raw_url FROM api_consumers WHERE project_id = ?");
            $stmtCons->execute([$projectId]);
            $seenHttp = [];
            while ($c = $stmtCons->fetch()) {
                $sf = (int)$c['file_id'];
                if (preg_match('#/\.netlify/functions/([a-zA-Z0-9_-]+)#', (string)$c['raw_url'], $m)) {
                    $fnName = strtolower($m[1]);
                    $tf = $pathToFileId["netlify/functions/{$fnName}.js"]
                       ?? $pathToFileId["netlify/functions/{$fnName}.ts"]
                       ?? null;
                    if ($tf && $tf !== $sf && !isset($seenHttp["{$sf}->{$tf}"])) {
                        $seenHttp["{$sf}->{$tf}"] = true;
                        $fileEdges[] = ['src' => $sf, 'tgt' => $tf, 'dashed' => true, 'label' => 'HTTP call'];
                    }
                }
            }
        } catch (Throwable) {}

        $lines = ['flowchart TD'];
        $renderedFileNodes = [];

        foreach ($folders as $f) {
            $pid = $folderId[$f];
            $flist = $filesByFolder[$f];
            $showFilesInThisFolder = !$over40 || ($showFilesFolder !== '' && $showFilesFolder === $f);

            if ($showFilesInThisFolder) {
                $lbl = $this->sanitizeLabel($f) . ' (' . count($flist) . ' files)';
                $lines[] = "  subgraph {$pid}[\"{$lbl}\"]";
                foreach ($flist as $fileItem) {
                    $nid = 'F_' . $fileItem['id'];
                    $renderedFileNodes[$fileItem['id']] = $nid;
                    $lines[] = "    {$nid}[\"{$this->sanitizeLabel($fileItem['name'])}\"]";
                }
                $lines[] = "  end";
            } else {
                $lbl = $this->sanitizeLabel($f) . ' (' . count($flist) . ' files)';
                $lines[] = "  {$pid}[\"{$lbl}\"]";
            }
        }

        $edgeCount = 0;
        $seenOut = [];
        foreach ($fileEdges as $fe) {
            $srcNode = $renderedFileNodes[$fe['src']] ?? ($folderId[$fileFolder[$fe['src']] ?? ''] ?? null);
            $tgtNode = $renderedFileNodes[$fe['tgt']] ?? ($folderId[$fileFolder[$fe['tgt']] ?? ''] ?? null);
            if (!$srcNode || !$tgtNode || $srcNode === $tgtNode) continue;

            $k = $srcNode . '->' . $tgtNode . ':' . ($fe['dashed'] ? '1' : '0');
            if (isset($seenOut[$k])) continue;
            $seenOut[$k] = true;

            if ($fe['dashed']) {
                $lines[] = "  {$srcNode} -. \"{$fe['label']}\" .-> {$tgtNode}";
            } else {
                $lines[] = "  {$srcNode} --> {$tgtNode}";
            }
            $edgeCount++;
        }

        $graphBuilt = ($proj['graph_status'] ?? 'not_started') === 'done';
        $noLinksReason = null;
        if ($edgeCount === 0) {
            $noLinksReason = $graphBuilt ? 'no_links' : 'graph_not_built';
        }

        return [
            'type'            => 'package',
            'mermaid'         => implode("\n", $lines),
            'empty_reason'    => null,
            'graph_built'     => $graphBuilt,
            'over_40_files'   => $over40,
            'folders'         => $folders,
            'no_links_reason' => $noLinksReason,
            'counts'          => ['packages' => count($folders), 'files' => $totalFiles, 'edges' => $edgeCount],
            'truncated'       => $truncated,
        ];
    }

    private function requireParsedProject(int $projectId): array
    {
        $stmt = $this->db->prepare("SELECT id, parse_status, graph_status FROM projects WHERE id = ?");
        $stmt->execute([$projectId]);
        $proj = $stmt->fetch();
        if (!$proj) {
            throw new RuntimeException("Project #{$projectId} not found.");
        }
        if (($proj['parse_status'] ?? 'not_started') !== 'done') {
            throw new RuntimeException("Code parsing must be completed before generating UML diagrams.");
        }
        return $proj;
    }

    private function normalizeFolder(string $path): string
    {
        $dir = dirname(str_replace('\\', '/', $path));
        return ($dir === '.' || $dir === '') ? '(root)' : $dir;
    }

    private function sanitizeLabel(string $s): string
    {
        $clean = str_replace(["\r", "\n", "\t"], ' ', $s);
        $clean = preg_replace('/[\$\\\\<>{}"\';`]/', '', $clean);
        return trim($clean) ?: 'item';
    }
}
