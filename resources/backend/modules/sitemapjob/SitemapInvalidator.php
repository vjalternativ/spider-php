<?php

class SitemapInvalidator
{

    /**
     * Invalidate the sitemap for a module after a record is soft-deleted.
     *
     * The sitemap job is incremental: pages already written are stamped with
     * the job token and skipped on later passes. A page soft-deleted after it
     * was written therefore stays in the generated XML files. This clears the
     * module's sitemap rows, removes the matching <url> entry from already
     * generated files, and queues the job so the next generation rebuilds the
     * module from scratch (including deleting any stale temporary files).
     *
     * @param string $module
     * @param array $record
     */
    public static function invalidateOnDelete($module, $record = array())
    {
        $db = lib_database::getInstance();
        $moduleSql = addslashes($module);

        $jobs = $db->getrows("select * from sitemapjob where deleted=0 and page_module='" . $moduleSql . "'");
        $sitemapRow = $db->getrow("select id from sitemap where page_module='" . $moduleSql . "' limit 1");

        if (! $jobs && ! $sitemapRow) {
            return;
        }

        if (! array_key_exists('alias', $record) && ! empty($record['id'])) {
            $row = $db->getrow("select alias from " . $module . " where id='" . addslashes($record['id']) . "'");
            if ($row && array_key_exists('alias', $row)) {
                $record['alias'] = $row['alias'];
            }
        }

        if ($jobs) {
            self::removeUrlFromGeneratedFiles($module, $record, $jobs);
        }

        // Same cleanup as preCleanupSiteMaps(): force a fresh sitemap row/file.
        $db->query("delete from sitemap where page_module='" . $moduleSql . "'");

        $entity = lib_entity::getInstance();
        foreach ($jobs as $job) {
            $job['jobstatus'] = 'queued';
            $job['rowindex'] = 0;
            $job['offsetval'] = 0;
            $job['token'] = '';
            $entity->save('sitemapjob', $job);
        }
    }

    private static function removeUrlFromGeneratedFiles($module, $record, $jobs)
    {
        $vjconfig = lib_config::getInstance()->getConfig();
        if (empty($vjconfig['storage_basepath'])) {
            return;
        }

        $alias = isset($record['alias']) ? trim($record['alias']) : '';
        $baseurl = isset($vjconfig['baseurl']) ? $vjconfig['baseurl'] : '';

        $locs = array();
        foreach ($jobs as $job) {
            $prefix = isset($job['page_prefix']) ? $job['page_prefix'] : '';
            $aliasValue = $alias;
            $jobBaseurl = $baseurl;

            if ($aliasValue == 'page' || $aliasValue == 'home') {
                $aliasValue = '';
                $prefix = '';
                $jobBaseurl = rtrim($jobBaseurl, '/');
            } else if ($aliasValue === '') {
                continue;
            }

            $locs[] = $jobBaseurl . $prefix . $aliasValue;
        }
        $locs = array_unique($locs);
        if (! $locs) {
            return;
        }

        $dir = $vjconfig['storage_basepath'] . 'sitemaps/' . $module . '/';
        $files = glob($dir . 'sitemap-*.xml');
        if (! $files) {
            return;
        }

        foreach ($files as $file) {
            $xmlDoc = new DOMDocument();
            $xmlDoc->preserveWhiteSpace = false;
            $xmlDoc->formatOutput = true;

            $previous = libxml_use_internal_errors(true);
            $loaded = $xmlDoc->load($file);
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            if (! $loaded) {
                continue;
            }

            $remove = array();
            $urlNodes = $xmlDoc->getElementsByTagName('url');
            foreach ($urlNodes as $urlNode) {
                $locValue = null;
                foreach ($urlNode->childNodes as $child) {
                    if ($child->nodeName == 'loc') {
                        $locValue = trim($child->nodeValue);
                        break;
                    }
                }
                if ($locValue !== null && in_array($locValue, $locs, true)) {
                    $remove[] = $urlNode;
                }
            }

            $changed = false;
            foreach ($remove as $urlNode) {
                if ($urlNode->parentNode) {
                    $urlNode->parentNode->removeChild($urlNode);
                    $changed = true;
                }
            }
            if ($changed) {
                $xmlDoc->save($file);
            }
        }
    }
}

?>
