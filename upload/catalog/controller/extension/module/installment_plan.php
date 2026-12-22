<?php
class ControllerExtensionModuleInstallmentPlan extends Controller
{
    const EXT_MODULE = 'module_installment_plan';

    public function checkInstallment($product_info = array())
    {
        $plan_installment = '';

        if ($product_info['special']) {
            $price = $this->tax->calculate($product_info['special'], $product_info['tax_class_id'], $this->config->get('config_tax'));
        } else {
            $price = $this->tax->calculate($product_info['price'], $product_info['tax_class_id'], $this->config->get('config_tax'));
        }

        // VALIDAÇÃO PRECOCE - Preço deve ser maior que zero
        if ((float)$price <= 0) {
            return '';
        }

        // Validação de estoque
        $installment_product_out_of_stock = true;
        if (((int)$product_info['quantity'] <= 0 || (int)$product_info['quantity'] < (int)$product_info['minimum']) && !$this->config->get(self::EXT_MODULE . '_product_out_of_stock')) {
            $installment_product_out_of_stock = false;
        }

        if ($installment_product_out_of_stock) {
            $plan_installment = $this->getInstallment($price, (isset($product_info['product_page']) ? true : false));
        }

        return $plan_installment;
    }

    public function getInstallment($price, $product_page = false)
    {
        $this->load->language('extension/module/installment_plan');

        // Cache de configurações
        $config = [
            'installment_amount' => (float)$this->config->get(self::EXT_MODULE . '_installment_amount'),
            'total_installments' => (int)$this->config->get(self::EXT_MODULE . '_total_installments'),
            'interest_rate' => (float)$this->config->get(self::EXT_MODULE . '_interest_rate'),
            'total_interest_free' => (int)$this->config->get(self::EXT_MODULE . '_total_interest_free_installments')
        ];

        $show_total_amount = false;

        // Modo de exibição sem Simples nos cards dos produtos
        $show_mode = 'line';

        $text_mask = html_entity_decode($this->config->get(self::EXT_MODULE . '_notice_store_pages'));

        if ($product_page) {
            $text_mask = html_entity_decode($this->config->get(self::EXT_MODULE . '_notice_product_page'));

            // Modo de exibição para páginas de produtos
            $show_mode = $this->config->get(self::EXT_MODULE . '_show_mode');

            if ($this->config->get(self::EXT_MODULE . '_show_total_amount')) {
                $show_total_amount = true;
            }
        }

        //$data['total_installments'] = $this->config->get(self::EXT_MODULE . '_total_installments');

        $data['view_mode'] = $show_mode;

        $data['installments'] = array();

        // A 1ª parcela (preço à vista) sempre existe; as demais precisam atingir o valor mínimo
        $valid_installments = array();

        // Última parcela SEM juros (a 1ª sempre existe): usada nos modos simple/line e na linha-resumo
        $summary_installment = null;

        // Preço do produto (normal ou promocional), o mesmo em todas as parcelas
        $text_price = $this->currency->format($price, $this->session->data['currency']);

        for ($i = 1; $i <= max(1, $config['total_installments']); $i++) {
            // Calcular valor da parcela
            $is_interest_free = ($i == 1 || $i <= $config['total_interest_free'] || $config['interest_rate'] == 0);

            if ($is_interest_free) {
                $installment_value = $price / $i;
                $installment_text_sufix = $this->language->get('text_interest_free');
            } else {
                // Fórmula PMT para juros compostos
                $monthly_rate = $config['interest_rate'] / 100;
                $installment_value = ($price * $monthly_rate * pow(1 + $monthly_rate, $i)) / (pow(1 + $monthly_rate, $i) - 1);
                $installment_text_sufix = $this->language->get('text_interest');
            }

            if ($i == 1 || round($installment_value, 4) >= $config['installment_amount']) {
                $text_installment_value = $this->currency->format($installment_value, $this->session->data['currency']);
                $total_amount = '';

                if ($show_total_amount) {
                    $total_amount = $this->currency->format(($installment_value * $i), $this->session->data['currency']);
                }

                $installment_data = array(
                    'text' => str_replace(array('[PARCELA]', '[VALOR]', '[PRECO]', '[TIPO_JUROS]'), array($i, $text_installment_value, $text_price, $installment_text_sufix), $text_mask),
                    'installment' => $i,
                    'value' => $text_installment_value,
                    'interest_type' => $installment_text_sufix,
                    'total' => $total_amount
                );

                $valid_installments[] = $installment_data;

                if ($is_interest_free) {
                    $summary_installment = $installment_data;
                }
            }
        }

        // Definir quais parcelas mostrar baseado no modo
        if ($show_mode == 'modal' || $show_mode == 'grid') {
            // Modos Modal/Grid: mostra todas as parcelas válidas
            $data['installments'] = $valid_installments;
        } else {
            // Modos Simples/Line: mostra apenas a última parcela SEM juros
            $data['installments'] = array($summary_installment);
        }

        $data['interest_text'] = '';

        if (($show_mode == 'modal' || $show_mode == 'grid') && $config['interest_rate']) {
            $data['interest_text'] = str_replace('[JUROS]', $config['interest_rate'], $this->language->get('text_interest_rate'));
        }

        $data['text_installment_line'] = ($show_mode == 'modal' || $show_mode == 'grid') ? $summary_installment['text'] : '';

        return $this->load->view('extension/module/installment_plan', $data);
    }

    public function updateInstallments()
    {

        $this->load->model('catalog/product');

        $json = array('status' => 'error', 'installments' => '');

        $product_id = (int)$this->request->post['product_id'];

        $product_info = $this->model_catalog_product->getProduct($product_id);

        if ($product_info) {
            $quantity = (int)$this->request->post['quantity'];

            // Soma das opções selecionadas, SEM imposto (o imposto é aplicado uma única vez, no total)
            $options_price = 0;

            $selected = !empty($this->request->post['option']) ? $this->request->post['option'] : array();

            if ($selected && (!$this->config->get('config_customer_price') || $this->customer->isLogged())) {
                foreach ($this->model_catalog_product->getProductOptions($product_id) as $option) {
                    if (!isset($selected[$option['product_option_id']])) {
                        continue;
                    }

                    // (array) atende select/radio (valor único) e checkbox (lista)
                    $selected_values = (array)$selected[$option['product_option_id']];

                    foreach ($option['product_option_value'] as $option_value) {
                        if (in_array($option_value['product_option_value_id'], $selected_values) && ($option_value['subtract'] || $option_value['quantity'] > 0)) {
                            if ($option_value['price_prefix'] === '+') {
                                $options_price += (float)$option_value['price'];
                            } elseif ($option_value['price_prefix'] === '-') {
                                $options_price -= (float)$option_value['price'];
                            }
                        }
                    }
                }
            }

            // Mesma prioridade do carrinho: promoção > desconto por quantidade > preço normal
            // Verifica se há preço promocional (special) com prioridade sobre o preço normal
            if (isset($product_info['special']) && $product_info['special'] > 0 && $product_info['special'] < $product_info['price']) {
                $base_price = $product_info['special'];
            } else {
                $this->load->model('extension/module/installment_plan');
                $discount_price = $this->model_extension_module_installment_plan->getProductDiscount($product_id, $quantity);

                if ($discount_price) {
                    $base_price = $discount_price;
                } else {
                    $base_price = $product_info['price'];
                }
            }

            $price = $this->tax->calculate($base_price + $options_price, $product_info['tax_class_id'], $this->config->get('config_tax')) * $quantity;

            if ((float)$price > 0) {
                if ($this->config->get(self::EXT_MODULE . '_update_value')) {
                    $json['installments'] = $this->getInstallment($price, true);
                    $json['status'] = 'success';
                }
            }
        }

        $this->response->addHeader('Content-Type: application/json');
        $this->response->setOutput(json_encode($json));
    }
}