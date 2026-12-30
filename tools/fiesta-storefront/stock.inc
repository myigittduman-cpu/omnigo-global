        // This check is advisory. The locked reservation still decides the order.
        if($project===FiestaPaytr::SITE&&$method==='paytr'&&($input['checkStock']??false)===true){
            $requested=[];
            foreach($quote['lines'] as $line){
                $sku=trim($line['sku']);
                $requested[$sku]=($requested[$sku]??0)+$line['quantity'];
            }
            $available=(new WebsiteOrderStock($this->db))->availability((int)$row['company_id'],$project,array_keys($requested));
            $quote['stockReady']=true;
            foreach($requested as $sku=>$units){
                if(($available[$sku][0]??0)<$units){
                    $quote['stockReady']=false;
                    break;
                }
            }
        }
