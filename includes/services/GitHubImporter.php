<?php
/**
 * GitHubImporter
 *
 * Secure repository cloning, branch resolution, and commit tracking.
 * Features: Strict URL whitelist, argument escaping, git ls-remote / REST API fallback,
 * and automated .git removal after commit capture.
 */

class GitHubImporter
{
    private const GITHUB_URL_REGEX = '#^https://github\.com/([a-zA-Z0-9_.-]+)/([a-zA-Z0-9_.-]+?)(?:\.git)?$#';
    private const BRANCH_REGEX = '#^(?!-)[a-zA-Z0-9_./-]+$#';

    /**
     * Parse and validate a GitHub repository URL.
     *
     * @return array [owner, repo, normalized_url]
     * @throws InvalidArgumentException
     */
    public static function parseUrl(string $url): array
    {
        $url = trim($url);

        // Disallow query strings, fragments, spaces
        if (str_contains($url, '?') || str_contains($url, '#') || str_contains($url, ';') || str_contains($url, '&')) {
            throw new InvalidArgumentException('Invalid GitHub repository URL. Query parameters and special characters are not allowed.');
        }

        if (!preg_match(self::GITHUB_URL_REGEX, $url, $matches)) {
            throw new InvalidArgumentException('URL must be a valid public GitHub repository: https://github.com/owner/repository');
        }

        $owner = $matches[1];
        $repo  = rtrim($matches[2], '.');

        // Security check on owner/repo names
        if ($owner === '' || $repo === '' || str_contains($owner, '..') || str_contains($repo, '..')) {
            throw new InvalidArgumentException('Invalid GitHub repository owner or name.');
        }

        $normalizedUrl = "https://github.com/{$owner}/{$repo}.git";

        return [
            'owner'          => $owner,
            'repo'           => $repo,
            'normalized_url' => $normalizedUrl,
        ];
    }

    /**
     * Validate a Git branch name.
     *
     * @throws InvalidArgumentException
     */
    public static function validateBranch(string $branch): string
    {
        $branch = trim($branch);
        if ($branch === '') {
            throw new InvalidArgumentException('Branch name cannot be empty.');
        }

        if (str_contains($branch, '..') || str_starts_with($branch, '-') || !preg_match(self::BRANCH_REGEX, $branch)) {
            throw new InvalidArgumentException('Invalid branch name. Must contain only letters, numbers, hyphens, underscores, slashes, or dots.');
        }

        return $branch;
    }

    /**
     * Fetch all remote branches for a repository.
     *
     * @return array ['branches' => string[], 'default' => string]
     * @throws RuntimeException
     */
    public static function fetchBranches(string $url): array
    {
        $parsed = self::parseUrl($url);
        $repoUrl = $parsed['normalized_url'];

        $branches = [];
        $defaultBranch = 'main';

        // Method 1: git ls-remote --heads
        $cmd = 'git ls-remote --heads ' . escapeshellarg($repoUrl) . ' 2>&1';
        $output = [];
        $returnCode = 1;

        @exec($cmd, $output, $returnCode);

        if ($returnCode === 0 && !empty($output)) {
            foreach ($output as $line) {
                // Format: <hash>\trefs/heads/<branch>
                if (preg_match('#refs/heads/(.+)$#', trim($line), $m)) {
                    $branch = trim($m[1]);
                    if ($branch !== '') {
                        $branches[] = $branch;
                    }
                }
            }
        }

        // Method 2: Fallback to GitHub REST API if git failed or returned empty
        if (empty($branches)) {
            $apiUrl = "https://api.github.com/repos/{$parsed['owner']}/{$parsed['repo']}/branches?per_page=100";
            $apiRes = self::callGitHubApi($apiUrl);

            if ($apiRes['status'] === 404) {
                throw new RuntimeException('Repository not found. Please ensure the repository is public and the URL is spelled correctly.');
            }

            if ($apiRes['status'] === 403) {
                throw new RuntimeException('GitHub API rate limit reached or access restricted. Please try again later.');
            }

            if ($apiRes['status'] !== 200 || !is_array($apiRes['data'])) {
                throw new RuntimeException('Could not connect to GitHub repository. Verify the repository is public.');
            }

            foreach ($apiRes['data'] as $b) {
                if (isset($b['name'])) {
                    $branches[] = $b['name'];
                }
            }
        }

        if (empty($branches)) {
            throw new RuntimeException('No branches found or repository is private / unavailable.');
        }

        // Determine best default branch
        if (in_array('main', $branches, true)) {
            $defaultBranch = 'main';
        } elseif (in_array('master', $branches, true)) {
            $defaultBranch = 'master';
        } else {
            $defaultBranch = $branches[0];
        }

        return [
            'branches' => array_values(array_unique($branches)),
            'default'  => $defaultBranch,
        ];
    }

    /**
     * Clone repository into target destination with --depth 1.
     *
     * @return array [commit_hash, target_path]
     * @throws RuntimeException
     */
    public static function cloneRepo(string $url, string $branch, string $targetDir): array
    {
        $parsed = self::parseUrl($url);
        $branch = self::validateBranch($branch);

        $targetDir = rtrim(str_replace('\\', '/', $targetDir), '/');
        if (is_dir($targetDir)) {
            $projectService = new ProjectService();
            $projectService->deleteDirectory($targetDir);
        }

        $parent = dirname($targetDir);
        if (!is_dir($parent)) {
            mkdir($parent, 0755, true);
        }

        $cloneCmd = sprintf(
            'git clone --depth 1 --single-branch --branch %s %s %s 2>&1',
            escapeshellarg($branch),
            escapeshellarg($parsed['normalized_url']),
            escapeshellarg($targetDir)
        );

        $output = [];
        $code = 1;
        @exec($cloneCmd, $output, $code);

        if ($code !== 0 || !is_dir($targetDir)) {
            $msg = implode(' ', array_slice($output, -3));
            if (str_contains($msg, 'Remote branch') && str_contains($msg, 'not found')) {
                throw new RuntimeException("Branch '{$branch}' not found in remote repository.");
            }
            if (str_contains($msg, 'Repository not found') || str_contains($msg, 'Authentication failed')) {
                throw new RuntimeException('Repository not found or requires authentication.');
            }
            throw new RuntimeException("Git clone failed: " . ($msg ?: 'Unknown error.'));
        }

        // Capture commit hash
        $commitHash = null;
        $hashCmd = 'git -C ' . escapeshellarg($targetDir) . ' rev-parse HEAD 2>&1';
        $hashOutput = [];
        $hashCode = 1;
        @exec($hashCmd, $hashOutput, $hashCode);
        if ($hashCode === 0 && !empty($hashOutput[0])) {
            $commitHash = trim($hashOutput[0]);
        }

        // Remove .git folder immediately for security & storage conservation
        $gitDir = $targetDir . '/.git';
        if (is_dir($gitDir)) {
            $service = new ProjectService();
            $service->deleteDirectory($gitDir);
        }

        return [
            'commit_hash' => $commitHash,
            'target_path' => $targetDir,
        ];
    }

    /**
     * GitHub REST API helper.
     */
    private static function callGitHubApi(string $url): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERAGENT      => 'CodeLens-AI-Platform',
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);

        $raw = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return [
            'status' => $status,
            'data'   => ($raw ? json_decode($raw, true) : null),
        ];
    }
}
