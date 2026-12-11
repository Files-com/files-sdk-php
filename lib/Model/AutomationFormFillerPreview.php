<?php

namespace Files\Model;

use Files\Api;
use Files\Logger;

require_once __DIR__ . '/../Files.php';

/**
 * AutomationFormFillerPreview API model.
 *
 * @property int|null $id Form Filler inspection or preview ID.
 * @property int|null $workspace_id Workspace ID. `0` means the default workspace.
 * @property string|null $mode Operation: inspect or preview.
 * @property string|null $status Status: pending, processing, completed, or failed.
 * @property string|null $format Template format: docx, xlsx, or pdf.
 * @property object[]|null $fields Placeholders and block tags with their document locations, or named PDF fields with their types, options, and maximum text lengths.
 * @property object|null $error Failure type and message.
 * @property string|null $preview_url Signed PDF preview URL valid for ten minutes.
 * @property string|null $created_at Creation time. Records and generated files expire after 24 hours.
 * @property string|null $template_file DOCX, XLSX, or PDF template file path.
 * @property string|null $mapping_script TransformScript mapping script. Required for PDF templates.
 * @property bool|null $flatten_pdf Flatten filled PDF fields.
 * @property bool|null $shrink_pdf_text Automatically size PDF text fields to fit their values.
 * @package Files
 */
class AutomationFormFillerPreview
{
    private $attributes = [];
    private $options = [];
    private static $static_mapped_functions = [
        'list' => 'all',
    ];

    /**
     * Build a model from API attributes and retain its request options.
     *
     * @param array $attributes Initial model attributes, keyed by property name.
     * @param array $options Request options used by this model's operations.
     */
    public function __construct($attributes = [], $options = [])
    {
        foreach ($attributes as $key => $value) {
            $this->attributes[str_replace('?', '', $key)] = $value;
        }

        $this->options = $options;
    }

    /**
     * Set a model attribute locally; call save() to persist supported changes.
     *
     * @param string $name Attribute name.
     * @param mixed $value Attribute value.
     * @return void
     */
    public function __set($name, $value)
    {
        $this->attributes[$name] = $value;
    }

    /**
     * Read a model attribute.
     *
     * @param string $name Attribute name.
     * @return mixed The attribute value, or null when it is not set.
     */
    public function __get($name)
    {
        return isset($this->attributes[$name]) ? $this->attributes[$name] : null;
    }

    /**
     * Dispatch a legacy static alias, including list() to all().
     *
     * @param string $name Alias name.
     * @param array $arguments Arguments passed to the canonical method.
     * @return mixed The canonical method's result, or null for an unknown alias.
     */
    public static function __callStatic($name, $arguments)
    {
        if (in_array($name, array_keys(self::$static_mapped_functions))) {
            $method = self::$static_mapped_functions[$name];
            if (method_exists(__CLASS__, $method)) {
                return @self::$method(...$arguments);
            }
        }
    }

    /**
     * Whether this model has a nonempty primary key.
     *
     * @return bool
     */
    public function isLoaded()
    {
        return !!@$this->attributes['id'];
    }
    /**
     * Form Filler inspection or preview ID.
     *
     * @return int|null
     */
    public function getId()
    {
        return isset($this->attributes['id']) ? $this->attributes['id'] : null;
    }

    /**
     * Form Filler inspection or preview ID.
     *
     * @param int|null $value
     * @return int|null The assigned value.
     */
    public function setId($value)
    {
        return $this->attributes['id'] = $value;
    }
    /**
     * Workspace ID. `0` means the default workspace.
     *
     * @return int|null
     */
    public function getWorkspaceId()
    {
        return isset($this->attributes['workspace_id']) ? $this->attributes['workspace_id'] : null;
    }

    /**
     * Workspace ID. `0` means the default workspace.
     *
     * @param int|null $value
     * @return int|null The assigned value.
     */
    public function setWorkspaceId($value)
    {
        return $this->attributes['workspace_id'] = $value;
    }
    /**
     * Operation: inspect or preview.
     *
     * @return string|null
     */
    public function getMode()
    {
        return isset($this->attributes['mode']) ? $this->attributes['mode'] : null;
    }

    /**
     * Operation: inspect or preview.
     *
     * @param string|null $value
     * @return string|null The assigned value.
     */
    public function setMode($value)
    {
        return $this->attributes['mode'] = $value;
    }
    /**
     * Status: pending, processing, completed, or failed.
     *
     * @return string|null
     */
    public function getStatus()
    {
        return isset($this->attributes['status']) ? $this->attributes['status'] : null;
    }

    /**
     * Status: pending, processing, completed, or failed.
     *
     * @param string|null $value
     * @return string|null The assigned value.
     */
    public function setStatus($value)
    {
        return $this->attributes['status'] = $value;
    }
    /**
     * Template format: docx, xlsx, or pdf.
     *
     * @return string|null
     */
    public function getFormat()
    {
        return isset($this->attributes['format']) ? $this->attributes['format'] : null;
    }

    /**
     * Template format: docx, xlsx, or pdf.
     *
     * @param string|null $value
     * @return string|null The assigned value.
     */
    public function setFormat($value)
    {
        return $this->attributes['format'] = $value;
    }
    /**
     * Placeholders and block tags with their document locations, or named PDF fields with their types, options, and maximum text lengths.
     *
     * @return object[]|null
     */
    public function getFields()
    {
        return isset($this->attributes['fields']) ? $this->attributes['fields'] : null;
    }

    /**
     * Placeholders and block tags with their document locations, or named PDF fields with their types, options, and maximum text lengths.
     *
     * @param object[]|null $value
     * @return object[]|null The assigned value.
     */
    public function setFields($value)
    {
        return $this->attributes['fields'] = $value;
    }
    /**
     * Failure type and message.
     *
     * @return object|null
     */
    public function getError()
    {
        return isset($this->attributes['error']) ? $this->attributes['error'] : null;
    }

    /**
     * Failure type and message.
     *
     * @param object|null $value
     * @return object|null The assigned value.
     */
    public function setError($value)
    {
        return $this->attributes['error'] = $value;
    }
    /**
     * Signed PDF preview URL valid for ten minutes.
     *
     * @return string|null
     */
    public function getPreviewUrl()
    {
        return isset($this->attributes['preview_url']) ? $this->attributes['preview_url'] : null;
    }

    /**
     * Signed PDF preview URL valid for ten minutes.
     *
     * @param string|null $value
     * @return string|null The assigned value.
     */
    public function setPreviewUrl($value)
    {
        return $this->attributes['preview_url'] = $value;
    }
    /**
     * Creation time. Records and generated files expire after 24 hours.
     *
     * @return string|null
     */
    public function getCreatedAt()
    {
        return isset($this->attributes['created_at']) ? $this->attributes['created_at'] : null;
    }
    /**
     * DOCX, XLSX, or PDF template file path.
     *
     * @return string|null
     */
    public function getTemplateFile()
    {
        return isset($this->attributes['template_file']) ? $this->attributes['template_file'] : null;
    }

    /**
     * DOCX, XLSX, or PDF template file path.
     *
     * @param string|null $value
     * @return string|null The assigned value.
     */
    public function setTemplateFile($value)
    {
        return $this->attributes['template_file'] = $value;
    }
    /**
     * TransformScript mapping script. Required for PDF templates.
     *
     * @return string|null
     */
    public function getMappingScript()
    {
        return isset($this->attributes['mapping_script']) ? $this->attributes['mapping_script'] : null;
    }

    /**
     * TransformScript mapping script. Required for PDF templates.
     *
     * @param string|null $value
     * @return string|null The assigned value.
     */
    public function setMappingScript($value)
    {
        return $this->attributes['mapping_script'] = $value;
    }
    /**
     * Flatten filled PDF fields.
     *
     * @return bool|null
     */
    public function getFlattenPdf()
    {
        return isset($this->attributes['flatten_pdf']) ? $this->attributes['flatten_pdf'] : null;
    }

    /**
     * Flatten filled PDF fields.
     *
     * @param bool|null $value
     * @return bool|null The assigned value.
     */
    public function setFlattenPdf($value)
    {
        return $this->attributes['flatten_pdf'] = $value;
    }
    /**
     * Automatically size PDF text fields to fit their values.
     *
     * @return bool|null
     */
    public function getShrinkPdfText()
    {
        return isset($this->attributes['shrink_pdf_text']) ? $this->attributes['shrink_pdf_text'] : null;
    }

    /**
     * Automatically size PDF text fields to fit their values.
     *
     * @param bool|null $value
     * @return bool|null The assigned value.
     */
    public function setShrinkPdfText($value)
    {
        return $this->attributes['shrink_pdf_text'] = $value;
    }

    /**
     * Persist this model's attributes and replace them with the API response.
     *
     * @return bool True after the operation succeeds.
     * @throws \Files\Exception\FilesException When saving fails or updates are unsupported.
     */
    public function save()
    {
        if (@$this->attributes['id']) {
            throw new \Files\Exception\NotImplementedException('The AutomationFormFillerPreview object doesn\'t support updates.');
        } else {
            $new_obj = self::create($this->attributes, $this->options);
            $this->attributes = $new_obj->attributes;
            return true;
        }
    }


    /**
     * Show Automation Form Filler Preview
     *
     * GET /automation_form_filler_previews/{id}
     *
     * @param int $id Automation Form Filler Preview ID.
     * @param array $params Request parameters.
     * @param array $options Request options, including api_key, session_id, workspace_id and Guzzle options.
     * @return \Files\Model\AutomationFormFillerPreview
     * @throws \Files\Exception\FilesException When validation, configuration or an API request fails.
     */
    public static function find($id, $params = [], $options = [])
    {
        if (!is_array($params)) {
            throw new \Files\Exception\InvalidParameterException('$params must be of type array; received ' . gettype($params));
        }

        $params['id'] = $id;

        if (empty($params['id'])) {
            throw new \Files\Exception\MissingParameterException('Parameter missing: id');
        }

        if (isset($params['id']) && !is_int($params['id'])) {
            throw new \Files\Exception\InvalidParameterException('$id must be of type int; received ' . gettype(@$params['id']));
        }

        $response = Api::sendRequest('/automation_form_filler_previews/' . rawurlencode(strval(@$params['id'])) . '', 'GET', $params, $options);

        return new AutomationFormFillerPreview(Api::modelAttributes(isset($response->data) ? $response->data : null, $response->status), $options);
    }
    /**
     * Show Automation Form Filler Preview
     *
     * GET /automation_form_filler_previews/{id}
     *
     * Alias of find().
     *
     * @param int $id Automation Form Filler Preview ID.
     * @param array $params Request parameters.
     * @param array $options Request options, including api_key, session_id, workspace_id and Guzzle options.
     * @return \Files\Model\AutomationFormFillerPreview
     * @throws \Files\Exception\FilesException When validation, configuration or an API request fails.
     */
    public static function get($id, $params = [], $options = [])
    {
        return self::find($id, $params, $options);
    }

    /**
     * Create Automation Form Filler Preview
     *
     * POST /automation_form_filler_previews
     *
     * @param array $params Request parameters.
     *     - `mode` (string, required): Operation: inspect or preview. Allowed values: inspect, preview.
     *     - `template_file` (string, required): DOCX, XLSX, or PDF template file path.
     *     - `mapping_script` (string, optional): TransformScript mapping script. Required for PDF templates.
     *     - `flatten_pdf` (bool, optional): Flatten filled PDF fields.
     *     - `shrink_pdf_text` (bool, optional): Automatically size PDF text fields to fit their values.
     * @param array $options Request options, including api_key, session_id, workspace_id and Guzzle options.
     * @return \Files\Model\AutomationFormFillerPreview
     * @throws \Files\Exception\FilesException When validation, configuration or an API request fails.
     */
    public static function create($params = [], $options = [])
    {
        if (empty($params['mode'])) {
            throw new \Files\Exception\MissingParameterException('Parameter missing: mode');
        }

        if (empty($params['template_file'])) {
            throw new \Files\Exception\MissingParameterException('Parameter missing: template_file');
        }

        if (isset($params['mode']) && !is_string($params['mode'])) {
            throw new \Files\Exception\InvalidParameterException('$mode must be of type string; received ' . gettype(@$params['mode']));
        }

        if (isset($params['template_file']) && !is_string($params['template_file'])) {
            throw new \Files\Exception\InvalidParameterException('$template_file must be of type string; received ' . gettype(@$params['template_file']));
        }

        if (isset($params['mapping_script']) && !is_string($params['mapping_script'])) {
            throw new \Files\Exception\InvalidParameterException('$mapping_script must be of type string; received ' . gettype(@$params['mapping_script']));
        }

        if (isset($params['flatten_pdf']) && !is_scalar($params['flatten_pdf'])) {
            throw new \Files\Exception\InvalidParameterException('$flatten_pdf must be of type boolean; received ' . gettype(@$params['flatten_pdf']));
        }

        if (isset($params['shrink_pdf_text']) && !is_scalar($params['shrink_pdf_text'])) {
            throw new \Files\Exception\InvalidParameterException('$shrink_pdf_text must be of type boolean; received ' . gettype(@$params['shrink_pdf_text']));
        }

        $response = Api::sendRequest('/automation_form_filler_previews', 'POST', $params, $options);

        return new AutomationFormFillerPreview(Api::modelAttributes(isset($response->data) ? $response->data : null, $response->status), $options);
    }
}
