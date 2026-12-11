<?php

namespace Drupal\acme_api\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;

class SubscriptionForm extends FormBase {
  public function getFormId() { return 'acme_subscription'; }
  public function buildForm(array $form, FormStateInterface $form_state) { return $form; }
  public function submitForm(array &$form, FormStateInterface $form_state) {}
}
