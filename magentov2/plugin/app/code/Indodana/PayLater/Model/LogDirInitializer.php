<?php

namespace Indodana\PayLater\Model;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;

/**
 * IndodanaLogger (packages/common) writes to the INDODANA_LOG_DIR constant, and throws when it
 * is not defined. Inject this into every class that uses IndodanaLogger so the constant exists
 * on every request path. Magento's Filesystem creates the directory with the store's permissions.
 */
class LogDirInitializer
{
  public function __construct(Filesystem $filesystem)
  {
    if (!defined('INDODANA_LOG_DIR')) {
      $logDirectory = $filesystem->getDirectoryWrite(DirectoryList::LOG);
      $logDirectory->create('Indodana');
      define('INDODANA_LOG_DIR', $logDirectory->getAbsolutePath('Indodana') . DIRECTORY_SEPARATOR);
    }
  }
}
